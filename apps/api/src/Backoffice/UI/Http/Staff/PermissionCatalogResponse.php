<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Security\PermissionCatalog;

final readonly class PermissionCatalogResponse
{
    /**
     * @param list<PermissionGroupResponse> $groups
     */
    public function __construct(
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
