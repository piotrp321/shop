<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

final readonly class PickingPlanResponse
{
    /**
     * @param list<PickingPlanLineResponse> $lines
     */
    public function __construct(
        public array $lines,
    ) {
    }
}
