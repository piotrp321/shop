<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A group of the tree of permissions.')]
final readonly class PermissionGroupResponse
{
    /**
     * @param list<PermissionResponse> $permissions
     */
    public function __construct(
        #[OA\Property(example: 'orders')]
        public string $key,
        #[OA\Property(example: 'Zamówienia')]
        public string $label,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: PermissionResponse::class)))]
        public array $permissions,
    ) {
    }
}
