<?php

declare(strict_types=1);

namespace Jtech\Schedule;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Jtech\Support\Logger;
use RuntimeException;
use Throwable;

/**
 * Registry + runner tugas terjadwal.
 *
 * Definisi event aplikasi biasanya ditulis di file (konvensi root project):
 * `app/Schedule/schedule.php` yang mengembalikan Closure
 * `function (Scheduler $scheduler): void` — lihat `loadFromFile()`.
 *
 * Dedupe: `runDue()` tanpa $force menandai menit terakhir per event di
 * file state (default `{ROOTPATH}/storage/cache/schedule-state.json`),
 * supaya pemanggilan `php jtech schedule:run` yang tumpang-tindih dari
 * cron tiap menit tidak mengeksekusi event yang sama dua kali dalam
 * menit yang sama. Kegagalan memuat/menulis state bersifat fail-open
 * (event tetap dijalankan) dan dicatat ke log.
 */
final class Scheduler
{
    /** @var array<int, ScheduledEvent> */
    private array $events = [];

    /** @var Closure|null fn(string $command, array $args, ScheduledEvent $event): mixed */
    private ?Closure $commandRunner;

    private string $statePath;

    /**
     * @param string|null   $statePath     Path file state dedupe; null = default di bawah storage/cache.
     * @param Closure|null  $commandRunner Runner untuk event command; null = event command gagal saat dijalankan.
     */
    public function __construct(?string $statePath = null, ?Closure $commandRunner = null)
    {
        $this->commandRunner = $commandRunner;
        $this->statePath = $statePath ?? $this->defaultStatePath();
    }

    public function call(callable $handler, string $cron = '* * * * *'): ScheduledEvent
    {
        $event = ScheduledEvent::call($handler, $cron);
        $this->events[] = $event;

        return $event;
    }

    /**
     * @param array<int, string> $args
     */
    public function command(string $command, array $args = [], string $cron = '* * * * *'): ScheduledEvent
    {
        $event = ScheduledEvent::command($command, $args, $cron);
        $this->events[] = $event;

        return $event;
    }

    public function register(ScheduledEvent $event): static
    {
        $this->events[] = $event;

        return $this;
    }

    /**
     * Muat definisi event dari file aplikasi.
     *
     * File boleh mengembalikan:
     * - Closure `function (Scheduler $scheduler): void` (pola utama),
     * - instance Scheduler lain (event-nya digabung),
     * - array berisi ScheduledEvent.
     */
    public function loadFromFile(string $file): static
    {
        if (!is_file($file)) {
            throw new RuntimeException("File schedule tidak ditemukan: {$file}");
        }

        $definition = require $file;

        if ($definition instanceof Closure) {
            $definition($this);
        } elseif ($definition instanceof self) {
            foreach ($definition->events() as $event) {
                $this->register($event);
            }
        } elseif (is_array($definition)) {
            foreach ($definition as $event) {
                if (!$event instanceof ScheduledEvent) {
                    throw new InvalidArgumentException(
                        "File schedule {$file} harus berisi ScheduledEvent; ditemukan: " . get_debug_type($event)
                    );
                }
                $this->register($event);
            }
        } else {
            throw new InvalidArgumentException(
                "File schedule {$file} harus mengembalikan Closure, Scheduler, atau array<ScheduledEvent>."
            );
        }

        return $this;
    }

    /**
     * @return array<int, ScheduledEvent>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * @return array<int, ScheduledEvent>
     */
    public function dueEvents(DateTimeImmutable $now): array
    {
        return array_values(array_filter(
            $this->events,
            static fn(ScheduledEvent $event): bool => $event->isDue($now),
        ));
    }

    /**
     * Eksekusi event yang due pada $now.
     *
     * Dengan $force = true, SEMUA event dijalankan apa pun jadwal cron-nya
     * (mode trigger manual/testing) dan dedupe per-menit diabaikan.
     * Tanpa force, hanya event due yang jalan dan dedupe per-menit berlaku.
     *
     * Kegagalan satu event tidak menghentikan event lain dan tidak
     * melempar keluar; hasilnya dilaporkan per event dan dicatat ke log.
     *
     * @return array<int, array{event: ScheduledEvent, status: string, output: mixed, error: string|null}>
     */
    public function runDue(?DateTimeImmutable $now = null, bool $force = false): array
    {
        $now ??= new DateTimeImmutable('now');
        $results = [];

        $events = $force ? $this->events : $this->dueEvents($now);

        foreach ($events as $event) {
            if (!$force && $this->alreadyRanThisMinute($event, $now)) {
                $results[] = [
                    'event' => $event,
                    'status' => 'skipped',
                    'output' => 'Sudah dijalankan pada menit ini (dedupe).',
                    'error' => null,
                ];
                continue;
            }

            try {
                $output = $event->run($now, $this->commandRunner);
                $this->markRan($event, $now);

                Logger::info('Scheduled event selesai: ' . $event->getName(), [
                    'cron' => $event->cronExpression(),
                    'output' => is_scalar($output) || $output === null ? $output : get_debug_type($output),
                ]);

                $results[] = [
                    'event' => $event,
                    'status' => 'ran',
                    'output' => $output,
                    'error' => null,
                ];
            } catch (Throwable $e) {
                Logger::error('Scheduled event gagal: ' . $event->getName(), [
                    'cron' => $event->cronExpression(),
                    'exception' => $e->getMessage(),
                ]);

                $results[] = [
                    'event' => $event,
                    'status' => 'failed',
                    'output' => null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    public function setCommandRunner(?Closure $runner): static
    {
        $this->commandRunner = $runner;

        return $this;
    }

    public function statePath(): string
    {
        return $this->statePath;
    }

    private function defaultStatePath(): string
    {
        $root = defined('ROOTPATH') ? ROOTPATH : dirname(__DIR__, 2);

        return $root . '/storage/cache/schedule-state.json';
    }

    private function alreadyRanThisMinute(ScheduledEvent $event, DateTimeImmutable $now): bool
    {
        $state = $this->readState();
        $lastMinute = $state[$event->key()] ?? null;

        return $lastMinute === $now->format('Y-m-d H:i');
    }

    private function markRan(ScheduledEvent $event, DateTimeImmutable $now): void
    {
        $state = $this->readState();
        $state[$event->key()] = $now->format('Y-m-d H:i');
        $this->writeState($state);
    }

    /**
     * @return array<string, string>
     */
    private function readState(): array
    {
        if (!is_file($this->statePath)) {
            return [];
        }

        $raw = @file_get_contents($this->statePath);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, string> $state
     */
    private function writeState(array $state): void
    {
        try {
            $dir = dirname($this->statePath);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            @file_put_contents($this->statePath, json_encode($state));
        } catch (Throwable) {
            // State dedupe bersifat best-effort; kegagalan tulis tidak boleh
            // menggagalkan eksekusi event yang sudah telanjur jalan.
        }
    }
}
