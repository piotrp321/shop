<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The picking plan of an active reservation, by variant id.', required: ['lines'])]
final readonly class PickingPlanResponse
{
    /**
     * @param list<PickingPlanLineResponse> $lines
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: PickingPlanLineResponse::class)))]
        public array $lines,
    ) {
    }
}
