<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReport;

final readonly class SalesReportResponse
{
    /**
     * @param list<SalesReportPointResponse> $series
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $previousFrom,
        public string $previousTo,
        public string $granularity,
        public string $currency,
        public SalesReportTotalsResponse $current,
        public SalesReportTotalsResponse $previous,
        public SalesReportChangeResponse $change,
        public array $series,
        public SalesRankingResponse $ranking,
    ) {
    }

    public static function of(SalesReport $report): self
    {
        return new self(
            $report->from,
            $report->to,
            $report->previousFrom,
            $report->previousTo,
            $report->granularity->value,
            $report->currency,
            SalesReportTotalsResponse::of($report->current),
            SalesReportTotalsResponse::of($report->previous),
            SalesReportChangeResponse::of($report->change),
            array_map(SalesReportPointResponse::of(...), $report->series),
            SalesRankingResponse::of($report->ranking),
        );
    }
}
