<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\SalesFigures;
use App\Ordering\Application\Port\SalesReportReader;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every day of the page, also one without sales, from the daily buckets of the sales read model.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportSalesDaysHandler
{
    public function __construct(private SalesReportReader $reader)
    {
    }

    /**
     * @return list<SalesDay> empty after the last day
     */
    public function __invoke(ExportSalesDays $query): array
    {
        $first = null === $query->after ? $query->from : new \DateTimeImmutable($query->after)->modify('+1 day')->format('Y-m-d');
        if ($first > $query->to) {
            return [];
        }
        $last = new \DateTimeImmutable($first)->modify(\sprintf('+%d days', $query->limit - 1))->format('Y-m-d');
        $range = SalesReportRange::daily($first, min($last, $query->to));
        $buckets = $this->reader->buckets($range);

        $days = [];
        foreach ($range->buckets() as $index => $start) {
            $days[] = new SalesDay($start->format('Y-m-d'), SalesReportTotals::of($buckets[$index] ?? new SalesFigures()));
        }

        return $days;
    }
}
