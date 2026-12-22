<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\Query\SalesReportPoint;

final readonly class SalesReportPointResponse
{
    public function __construct(
        public ?string $start,
        public ?string $previousStart,
        public ?SalesReportValuesResponse $current,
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
