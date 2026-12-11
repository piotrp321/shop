<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The step of the chart of the sales report, chosen by the length of the range (docs/features/sales-reports/spec.md):
 * up to 2 days hours, up to 92 days days, up to 731 days weeks of 7 days from the start of the range, then calendar
 * months.
 */
enum SalesReportGranularity: string
{
    case Hour = 'hour';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';

    public static function ofDays(int $days): self
    {
        return match (true) {
            $days <= 2 => self::Hour,
            $days <= 92 => self::Day,
            $days <= 731 => self::Week,
            default => self::Month,
        };
    }
}
