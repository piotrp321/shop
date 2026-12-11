<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\SalesFigures;
use App\Ordering\Application\Port\SalesReportReader;
use App\Ordering\Domain\Currency;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The sales report from the read models: the buckets of both periods (their sums are the totals) and the ranking of
 * the current one. Whatever the number of orders, it reads at most the 16 rows of every hour of both periods and the
 * rows of the products of the days of the range.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetSalesReportHandler
{
    public function __construct(private SalesReportReader $reader)
    {
    }

    public function __invoke(GetSalesReport $query): SalesReport
    {
        $range = SalesReportRange::ofDays($query->from, $query->to);
        $previousRange = $range->previous();
        $current = $this->reader->buckets($range);
        $previous = $this->reader->buckets($previousRange);
        $previousStarts = $previousRange->buckets();

        $starts = $range->buckets();
        $series = [];
        for ($index = 0, $count = max(\count($starts), \count($previousStarts)); $index < $count; ++$index) {
            $series[] = new SalesReportPoint(
                $starts[$index] ?? null,
                $previousStarts[$index] ?? null,
                isset($starts[$index]) ? SalesReportPointValues::of($current[$index] ?? new SalesFigures()) : null,
                isset($previousStarts[$index]) ? SalesReportPointValues::of($previous[$index] ?? new SalesFigures()) : null,
            );
        }
        $currentTotals = SalesReportTotals::of(self::sum($current));
        $previousTotals = SalesReportTotals::of(self::sum($previous));

        return new SalesReport(
            $range->firstDay(),
            $range->lastDay(),
            $previousRange->firstDay(),
            $previousRange->lastDay(),
            $range->granularity,
            Currency::PLN->value,
            $currentTotals,
            $previousTotals,
            SalesReportChange::between($currentTotals, $previousTotals),
            $series,
            $this->reader->ranking($range, GetSalesReport::RANKING_SIZE),
        );
    }

    /**
     * @param array<int, SalesFigures> $buckets
     */
    private static function sum(array $buckets): SalesFigures
    {
        return array_reduce($buckets, static fn (SalesFigures $sum, SalesFigures $bucket): SalesFigures => $sum->plus($bucket), new SalesFigures());
    }
}
