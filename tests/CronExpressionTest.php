<?php

declare(strict_types=1);

namespace Jtech\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Jtech\Schedule\CronExpression;
use Jtech\Schedule\ScheduledEvent;
use PHPUnit\Framework\TestCase;

final class CronExpressionTest extends TestCase
{
    // 2024-01-01 adalah Senin.
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2024-01-01 ' . $time . ':00');
    }

    public function testEveryMinuteMatchesAlways(): void
    {
        $cron = new CronExpression('* * * * *');

        self::assertTrue($cron->matches($this->at('00:00')));
        self::assertTrue($cron->matches($this->at('23:59')));
    }

    public function testStepMinutes(): void
    {
        $cron = new CronExpression('*/15 * * * *');

        self::assertTrue($cron->matches($this->at('10:00')));
        self::assertTrue($cron->matches($this->at('10:15')));
        self::assertFalse($cron->matches($this->at('10:07')));
    }

    public function testRangeHoursAndListDays(): void
    {
        $cron = new CronExpression('0 9-17 1,15 * *');

        self::assertTrue($cron->matches(new DateTimeImmutable('2024-01-15 09:00')));
        self::assertFalse($cron->matches(new DateTimeImmutable('2024-01-15 08:00')));
        self::assertFalse($cron->matches(new DateTimeImmutable('2024-01-16 09:00')));
    }

    public function testWeekdayRange(): void
    {
        $cron = new CronExpression('0 0 * * 1-5');

        // 2024-01-01 Senin, 2024-01-06 Sabtu.
        self::assertTrue($cron->matches(new DateTimeImmutable('2024-01-01 00:00')));
        self::assertFalse($cron->matches(new DateTimeImmutable('2024-01-06 00:00')));
    }

    public function testDomDowOrSemantics(): void
    {
        // DOM=15 DAN DOW=Senin dibatasi keduanya: cocok bila salah satu cocok (Vixie).
        $cron = new CronExpression('0 0 15 * 1');

        self::assertTrue($cron->matches(new DateTimeImmutable('2024-01-15 00:00'))); // tgl 15 sekaligus Senin
        self::assertTrue($cron->matches(new DateTimeImmutable('2024-01-08 00:00'))); // Senin, bukan tgl 15
        self::assertTrue($cron->matches(new DateTimeImmutable('2024-02-15 00:00'))); // tgl 15, bukan Senin
        self::assertFalse($cron->matches(new DateTimeImmutable('2024-01-09 00:00'))); // Selasa tgl 9
    }

    public function testSundayAsZeroAndSeven(): void
    {
        // 2024-01-07 adalah Minggu.
        $sunday = new DateTimeImmutable('2024-01-07 00:00');

        self::assertTrue((new CronExpression('0 0 * * 0'))->matches($sunday));
        self::assertTrue((new CronExpression('0 0 * * 7'))->matches($sunday));
    }

    public function testInvalidExpressionsThrow(): void
    {
        foreach (['* * * *', '61 * * * *', '* 24 * * *', 'a b c d e', '*/0 * * * *', '5-1 * * * *'] as $bad) {
            try {
                new CronExpression($bad);
                self::fail("Ekspresi invalid seharusnya ditolak: {$bad}");
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testEventHelpersBuildExpectedCron(): void
    {
        $event = ScheduledEvent::call(static fn() => null);

        self::assertSame('*/5 * * * *', $event->everyMinutes(5)->cronExpression());
        self::assertSame('30 * * * *', $event->hourlyAt(30)->cronExpression());
        self::assertSame('15 3 * * *', $event->dailyAt('03:15')->cronExpression());
        self::assertSame('0 0 * * 1', $event->weeklyOn(1)->cronExpression());
        self::assertSame('0 6 1 * *', $event->monthlyOn(1, '06:00')->cronExpression());
        self::assertSame('45 7 * * 1-5', $event->weekdays('07:45')->cronExpression());
    }

    public function testEventTimeValidation(): void
    {
        $event = ScheduledEvent::call(static fn() => null);

        $this->expectException(InvalidArgumentException::class);
        $event->dailyAt('24:00');
    }
}
