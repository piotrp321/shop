<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\StaffAccessView;
use App\Backoffice\UI\Http\StaffRoleRefResponse;

final readonly class StaffAccessResponse
{
    /**
     * @param list<StaffRoleRefResponse>        $roles
     * @param list<string>                      $permissions
     * @param list<EffectivePermissionResponse> $effective
     */
    public function __construct(
        public bool $superAdmin,
        public array $roles,
        public array $permissions,
        public array $effective,
        public int $version,
        public bool $canManage,
    ) {
    }

    public static function of(StaffAccessView $view): self
    {
        return new self(
            $view->superAdmin,
            StaffRoleRefResponse::list($view->roles),
            $view->permissions,
            array_map(static fn (array $permission): EffectivePermissionResponse => new EffectivePermissionResponse(
                $permission['key'],
                array_map(static fn (array $source): PermissionSourceResponse => new PermissionSourceResponse(
                    $source['type'],
                    $source['roleId'] ?? null,
                    $source['roleName'] ?? null,
                ), $permission['sources']),
            ), $view->effective),
            $view->version,
            $view->canManage,
        );
    }
}
