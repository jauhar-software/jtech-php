<?php

declare(strict_types=1);

namespace Jtech\Schedule;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Satu tugas terjadwal: callable PHP atau command CLI project (`php jtech <cmd>`),
 * dengan ekspresi cron dan helper interval gaya Laravel.
 */
final class ScheduledEvent
{
    private string $cron = '* * * * *';
    private CronExpression $expression;
    private ?string $name = null;
    private ?string $description = null;

    /**
     * @param Closure|callable|null $handler Callable untuk event `call`; null untuk event `command`.
     * @param string|null           $command Nama command CLI (tanpa `php jtech`), untuk event `command`.
     * @param array<int, string>    $commandArgs Argumen tambahan command, masing-masing satu argv.
     */
    public function __construct(
        private readonly mixed $handler = null,
        private readonly ?string $command = null,
        private readonly array $commandArgs = [],
    ) {
        if ($this->handler === null && $this->command === null) {
            throw new InvalidArgumentException('ScheduledEvent wajib memiliki handler callable atau command.');
        }
        $this->expression = new CronExpression($this->cron);
    }

    public static function call(callable $handler, string $cron = '* * * * *'): self
    {
        $event = new self($handler);
        $event->cron($cron);

        return $event;
    }

    /**
     * @param array<int, string> $args
     */
    public static function command(string $command, array $args = [], string $cron = '* * * * *'): self
    {
        $event = new self(null, $command, $args);
        $event->cron($cron);

        return $event;
    }

    // ---------------------------------------------------------
    // Builder cron / interval
    // ---------------------------------------------------------

    public function cron(string $expression): static
    {
        $this->expression = new CronExpression($expression);
        $this->cron = $this->expression->expression();

        return $this;
    }

    public function everyMinute(): static
    {
        return $this->cron('* * * * *');
    }

    public function everyMinutes(int $minutes): static
    {
        if ($minutes < 1 || $minutes > 59) {
            throw new InvalidArgumentException('everyMinutes harus antara 1 dan 59.');
        }

        return $this->cron("*/{$minutes} * * * *");
    }

    public function hourly(): static
    {
        return $this->cron('0 * * * *');
    }

    public function hourlyAt(int $minute): static
    {
        $this->assertRange($minute, 0, 59, 'menit');

        return $this->cron("{$minute} * * * *");
    }

    public function daily(): static
    {
        return $this->dailyAt('00:00');
    }

    public function dailyAt(string $time): static
    {
        [$hour, $minute] = $this->parseTimeOfDay($time);

        return $this->cron("{$minute} {$hour} * * *");
    }

    public function weekly(): static
    {
        return $this->weeklyOn(0, '00:00');
    }

    public function weeklyOn(int $dayOfWeek, string $time = '00:00'): static
    {
        $this->assertRange($dayOfWeek, 0, 7, 'hari-minggu');
        [$hour, $minute] = $this->parseTimeOfDay($time);

        return $this->cron("{$minute} {$hour} * * {$dayOfWeek}");
    }

    public function monthly(): static
    {
        return $this->monthlyOn(1, '00:00');
    }

    public function monthlyOn(int $dayOfMonth, string $time = '00:00'): static
    {
        $this->assertRange($dayOfMonth, 1, 31, 'hari-bulan');
        [$hour, $minute] = $this->parseTimeOfDay($time);

        return $this->cron("{$minute} {$hour} {$dayOfMonth} * *");
    }

    public function weekdays(string $time = '00:00'): static
    {
        [$hour, $minute] = $this->parseTimeOfDay($time);

        return $this->cron("{$minute} {$hour} * * 1-5");
    }

    public function weekends(string $time = '00:00'): static
    {
        [$hour, $minute] = $this->parseTimeOfDay($time);

        return $this->cron("{$minute} {$hour} * * 0,6");
    }

    // ---------------------------------------------------------
    // Metadata
    // ---------------------------------------------------------

    public function name(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function description(string $description): static
    {
        $this->description = trim($description);

        return $this;
    }

    public function getName(): string
    {
        if ($this->name !== null && $this->name !== '') {
            return $this->name;
        }

        return $this->command !== null
            ? 'command:' . $this->command . ($this->commandArgs !== [] ? ' ' . implode(' ', $this->commandArgs) : '')
            : 'callable#' . substr(hash('sha256', $this->cron . spl_object_hash($this)), 0, 8);
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function cronExpression(): string
    {
        return $this->cron;
    }

    public function type(): string
    {
        return $this->command !== null ? 'command' : 'call';
    }

    /**
     * Kunci stabil untuk state last-run (dedupe per menit).
     */
    public function key(): string
    {
        return hash('sha256', $this->getName() . '|' . $this->cron);
    }

    public function isDue(DateTimeImmutable $now): bool
    {
        return $this->expression->matches($now);
    }

    // ---------------------------------------------------------
    // Eksekusi
    // ---------------------------------------------------------

    /**
     * Jalankan event. Callable menerima DateTimeImmutable $now.
     * Event command diserahkan ke runner yang diinjeksikan Scheduler
     * (atau gagal jelas bila tidak ada runner).
     */
    public function run(DateTimeImmutable $now, ?Closure $commandRunner = null): mixed
    {
        if ($this->command !== null) {
            if ($commandRunner === null) {
                throw new RuntimeException(
                    "Event command '{$this->command}' tidak bisa dijalankan: tidak ada command runner (Scheduler belum dihubungkan ke CLI project)."
                );
            }

            return $commandRunner($this->command, $this->commandArgs, $this);
        }

        $handler = $this->handler;

        return $handler($now);
    }

    /**
     * @return array{name: string, description: string|null, cron: string, type: string, command: string|null}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->getName(),
            'description' => $this->description,
            'cron' => $this->cron,
            'type' => $this->type(),
            'command' => $this->command,
        ];
    }

    /**
     * @return array{0: int, 1: int} [jam, menit]
     */
    private function parseTimeOfDay(string $time): array
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($time), $m)) {
            throw new InvalidArgumentException("Format waktu harus HH:MM (00:00-23:59), diberikan: '{$time}'");
        }

        return [(int) $m[1], (int) $m[2]];
    }

    private function assertRange(int $value, int $min, int $max, string $label): void
    {
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException("{$label} harus antara {$min} dan {$max}, diberikan: {$value}");
        }
    }
}
