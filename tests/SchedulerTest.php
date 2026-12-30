<?php

declare(strict_types=1);

namespace Jtech\Tests;

use DateTimeImmutable;
use Jtech\Schedule\Scheduler;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    private string $statePath;

    protected function setUp(): void
    {
        $this->statePath = sys_get_temp_dir() . '/jtech-scheduler-test-' . uniqid() . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->statePath);
    }

    public function testOnlyDueEventsRun(): void
    {
        $ran = [];
        $scheduler = new Scheduler(statePath: $this->statePath);
        $scheduler->call(function () use (&$ran) {
            $ran[] = 'every';
        })->name('every');
        $scheduler->call(function () use (&$ran) {
            $ran[] = 'midnight';
        }, '0 0 * * *')->name('midnight');

        $results = $scheduler->runDue(new DateTimeImmutable('2024-01-01 10:30'), force: true);

        self::assertSame(['every'], $ran);
        self::assertCount(1, $results);
        self::assertSame('ran', $results[0]['status']);
    }

    public function testDedupeWithinSameMinuteUnlessForced(): void
    {
        $count = 0;
        $scheduler = new Scheduler(statePath: $this->statePath);
        $scheduler->call(function () use (&$count) {
            $count++;
        })->name('tick');

        $now = new DateTimeImmutable('2024-01-01 10:30:00');

        $scheduler->runDue($now);
        $second = $scheduler->runDue(new DateTimeImmutable('2024-01-01 10:30:45'));

        self::assertSame(1, $count);
        self::assertSame('skipped', $second[0]['status']);

        $scheduler->runDue($now, force: true);
        self::assertSame(2, $count);
    }

    public function testForceRunsAllEventsRegardlessOfDue(): void
    {
        $ran = [];
        $scheduler = new Scheduler(statePath: $this->statePath);
        $scheduler->call(function () use (&$ran) {
            $ran[] = 'midnight';
        }, '0 0 * * *')->name('midnight');

        $now = new DateTimeImmutable('2024-01-01 10:30');

        $scheduler->runDue($now);
        self::assertSame([], $ran);

        $scheduler->runDue($now, force: true);
        self::assertSame(['midnight'], $ran);
    }

    public function testFailedEventIsCapturedNotThrown(): void
    {
        $scheduler = new Scheduler(statePath: $this->statePath);
        $scheduler->call(static function (): void {
            throw new \RuntimeException('boom');
        })->name('broken');
        $scheduler->call(static fn(): string => 'ok')->name('healthy');

        $results = $scheduler->runDue(new DateTimeImmutable('2024-01-01 10:30'), force: true);

        self::assertSame('failed', $results[0]['status']);
        self::assertSame('boom', $results[0]['error']);
        self::assertSame('ran', $results[1]['status']);
        self::assertSame('ok', $results[1]['output']);
    }

    public function testLoadFromFileWithClosureDefinition(): void
    {
        $file = sys_get_temp_dir() . '/jtech-schedule-def-' . uniqid() . '.php';
        file_put_contents($file, <<<'PHP'
<?php
use Jtech\Schedule\Scheduler;
return function (Scheduler $scheduler): void {
    $scheduler->call(static fn(): string => 'dari file')->name('dari-file')->dailyAt('02:00');
};
PHP);

        try {
            $scheduler = (new Scheduler(statePath: $this->statePath))->loadFromFile($file);

            self::assertCount(1, $scheduler->events());
            self::assertSame('dari-file', $scheduler->events()[0]->getName());
            self::assertSame('0 2 * * *', $scheduler->events()[0]->cronExpression());
        } finally {
            @unlink($file);
        }
    }
}
