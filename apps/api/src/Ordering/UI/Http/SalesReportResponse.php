<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReport;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'The sales report of a range of days of Europe/Warsaw compared with as many days right before it.',
    required: ['from', 'to', 'previousFrom', 'previousTo', 'granularity', 'currency', 'current', 'previous', 'change', 'series', 'ranking'],
)]
final readonly class SalesReportResponse
{
    /**
     * @param list<SalesReportPointResponse> $series
     */
    public function __construct(
        #[OA\Property(format: 'date')]
        public string $from,
        #[OA\Property(format: 'date')]
        public string $to,
        #[OA\Property(format: 'date')]
        public string $previousFrom,
        #[OA\Property(format: 'date')]
        public string $previousTo,
        #[OA\Property(description: 'The step of the series: up to 2 days `hour`, up to 92 days `day`, up to 731 days `week` (7 days from `from`), then `month` (calendar months, the first from `from`).', enum: ['hour', 'day', 'week', 'month'])]
        public string $granularity,
        #[OA\Property(example: 'PLN')]
        public string $currency,
        #[OA\Property(ref: new Model(type: SalesReportTotalsResponse::class))]
        public SalesReportTotalsResponse $current,
        #[OA\Property(ref: new Model(type: SalesReportTotalsResponse::class))]
        public SalesReportTotalsResponse $previous,
        #[OA\Property(ref: new Model(type: SalesReportChangeResponse::class))]
        public SalesReportChangeResponse $change,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: SalesReportPointResponse::class)))]
        public array $series,
        #[OA\Property(ref: new Model(type: SalesRankingResponse::class))]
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
