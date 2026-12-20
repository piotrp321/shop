<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\StockTransferStepView;

final readonly class StockTransferStepResponse
{
    public function __construct(
        public string $at,
        public ?string $actorName,
    ) {
    }

    public static function of(?StockTransferStepView $step): ?self
    {
        return null === $step ? null : new self($step->at->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), $step->actorName);
    }
}
