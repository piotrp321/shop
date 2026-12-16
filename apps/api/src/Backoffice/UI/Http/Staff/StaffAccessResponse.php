<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\StaffAccessView;
use App\Backoffice\UI\Http\StaffRoleRefResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The access of a staff member: roles, direct permissions and the effective permissions with their sources.')]
final readonly class StaffAccessResponse
{
    /**
     * @param list<StaffRoleRefResponse>        $roles
     * @param list<string>                      $permissions
     * @param list<EffectivePermissionResponse> $effective
     */
    public function __construct(
        #[OA\Property(description: 'A superadministrator: every permission from the realm role, nothing to change in the panel.')]
        public bool $superAdmin,
        #[OA\Property(description: 'By name.', type: 'array', items: new OA\Items(ref: new Model(type: StaffRoleRefResponse::class)))]
        public array $roles,
        #[OA\Property(description: 'Direct permissions, in the order of the catalog.', type: 'array', items: new OA\Items(type: 'string'))]
        public array $permissions,
        #[OA\Property(description: 'Effective permissions, in the order of the catalog.', type: 'array', items: new OA\Items(ref: new Model(type: EffectivePermissionResponse::class)))]
        public array $effective,
        #[OA\Property(description: 'Sent back as `expectedVersion` with a change; 0 before the first change.', minimum: 0)]
        public int $version,
        #[OA\Property(description: 'The staff member of the request may change this access (permission `staff.roles.manage` and the dominance over the member).')]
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
