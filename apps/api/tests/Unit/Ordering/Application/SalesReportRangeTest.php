<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\Query\SalesReportGranularity;
use App\Ordering\Application\Query\SalesReportRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesReportRangeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, SalesReportGranularity, int}>
     */
    public static function ranges(): iterable
    {
        yield 'one day by hours' => ['2026-12-11', '2026-12-11', SalesReportGranularity::Hour, 24];
        yield 'the day the clocks go back has 25 hours' => ['2026-10-25', '2026-10-25', SalesReportGranularity::Hour, 25];
        yield 'the day the clocks go forward has 23 hours' => ['2026-03-29', '2026-03-29', SalesReportGranularity::Hour, 23];
        yield 'two days by hours' => ['2026-12-10', '2026-12-11', SalesReportGranularity::Hour, 48];
        yield 'three days by days' => ['2026-12-09', '2026-12-11', SalesReportGranularity::Day, 3];
        yield '92 days by days' => ['2026-09-11', '2026-12-11', SalesReportGranularity::Day, 92];
        yield '93 days by weeks from the first day' => ['2026-09-10', '2026-12-11', SalesReportGranularity::Week, 14];
        yield '731 days by weeks' => ['2025-01-01', '2026-12-31', SalesReportGranularity::Week, 105];
        yield '732 days by calendar months, the first from the first day' => ['2024-12-30', '2026-12-31', SalesReportGranularity::Month, 25];
    }

    #[DataProvider('ranges')]
    public function testTheStepAndTheBucketsFollowTheLengthOfTheRange(string $from, string $to, SalesReportGranularity $granularity, int $buckets): void
    {
        $range = SalesReportRange::ofDays($from, $to);

        self::assertSame($granularity, $range->granularity);
        self::assertCount($buckets, $range->buckets());
        self::assertEquals($range->start, $range->buckets()[0]);
    }

    public function testThePeriodBeforeHasAsManyDaysRightBeforeTheRange(): void
    {
        $previous = SalesReportRange::ofDays('2026-03-01', '2026-03-31')->previous();

        self::assertSame('2026-01-29', $previous->firstDay());
        self::assertSame('2026-02-28', $previous->lastDay());
        self::assertEquals(new \DateTimeImmutable('2026-01-29 00:00:00', new \DateTimeZone('Europe/Warsaw')), $previous->start);
    }

    public function testTheMonthsStartAtTheFirstOfEachMonthAfterTheFirstDay(): void
    {
        $buckets = SalesReportRange::ofDays('2024-12-30', '2026-12-31')->buckets();

        self::assertSame('2024-12-30 00:00 +01:00', $buckets[0]->format('Y-m-d H:i P'));
        self::assertSame('2025-01-01 00:00 +01:00', $buckets[1]->format('Y-m-d H:i P'));
        self::assertSame('2025-04-01 00:00 +02:00', $buckets[4]->format('Y-m-d H:i P'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'inverted' => ['2026-12-11', '2026-12-10'];
        yield 'over 3660 days' => ['2016-01-01', '2026-01-08'];
        yield 'no day' => ['2026-02-30', '2026-03-01'];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidRangeIsRefused(string $from, string $to): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SalesReportRange::ofDays($from, $to);
    }

    public function testTheLongestRangeIsAccepted(): void
    {
        self::assertSame(3660, SalesReportRange::ofDays('2016-01-01', '2026-01-07')->days);
    }
}
