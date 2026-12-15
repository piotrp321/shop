<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An effective permission with its sources.')]
final readonly class EffectivePermissionResponse
{
    /**
     * @param list<PermissionSourceResponse> $sources
     */
    public function __construct(
        #[OA\Property(example: 'orders.view')]
        public string $key,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: PermissionSourceResponse::class)))]
        public array $sources,
    ) {
    }
}
