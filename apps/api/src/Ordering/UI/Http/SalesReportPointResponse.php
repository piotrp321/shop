<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportPoint;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    description: 'The i-th bucket of the chart in both periods, as many as the longer period has; the start and the values of a period are null where it has no such bucket (an hour across a change of the clock, a calendar month, a week).',
    required: ['start', 'previousStart', 'current', 'previous'],
)]
final readonly class SalesReportPointResponse
{
    public function __construct(
        #[OA\Property(description: 'The start of the bucket of the current period (UTC).', format: 'date-time', nullable: true)]
        public ?string $start,
        #[OA\Property(description: 'The start of the bucket of the period before (UTC).', format: 'date-time', nullable: true)]
        public ?string $previousStart,
        #[OA\Property(nullable: true, oneOf: [new OA\Schema(ref: new Model(type: SalesReportValuesResponse::class))])]
        public ?SalesReportValuesResponse $current,
        #[OA\Property(nullable: true, oneOf: [new OA\Schema(ref: new Model(type: SalesReportValuesResponse::class))])]
        public ?SalesReportValuesResponse $previous,
    ) {
    }

    public static function of(SalesReportPoint $point): self
    {
        return new self(
            null === $point->start ? null : self::moment($point->start),
            null === $point->previousStart ? null : self::moment($point->previousStart),
            null === $point->current ? null : SalesReportValuesResponse::of($point->current),
            null === $point->previous ? null : SalesReportValuesResponse::of($point->previous),
        );
    }

    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
    }
}
