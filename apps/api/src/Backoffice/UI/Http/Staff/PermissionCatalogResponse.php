<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Security\PermissionCatalog;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The catalog of permissions as a tree, in its order (docs/features/staff-rbac/spec.md, "Katalog").')]
final readonly class PermissionCatalogResponse
{
    /**
     * @param list<PermissionGroupResponse> $groups
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: PermissionGroupResponse::class)))]
        public array $groups,
    ) {
    }

    public static function catalog(): self
    {
        return new self(array_map(
            static fn (array $group): PermissionGroupResponse => new PermissionGroupResponse(
                $group['key'],
                $group['label'],
                array_map(static fn (array $p): PermissionResponse => new PermissionResponse($p['key'], $p['label'], $p['description'], $p['requires']), $group['permissions']),
            ),
            PermissionCatalog::groups(),
        ));
    }
}
