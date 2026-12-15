<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessRules;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;

/**
 * The accounts of a page with their roles and the flags of the actor, from one query for the whole page.
 */
final readonly class StaffAccountViews
{
    public function __construct(private StaffPermissionsSource $permissions)
    {
    }

    /**
     * @param list<StaffAccount> $accounts
     *
     * @return list<StaffAccountView>
     */
    public function of(array $accounts, AccessActor $actor): array
    {
        $sets = $this->permissions->ofMany(array_map(static fn (StaffAccount $account): string => $account->id, $accounts));

        return array_map(static function (StaffAccount $account) use ($sets, $actor): StaffAccountView {
            $set = $sets[$account->id];
            $dominates = AccessRules::canManageStaff($actor, $account->id, $account->superAdmin, $set->permissions);

            return new StaffAccountView(
                $account,
                $account->superAdmin ? [] : $set->roles,
                $dominates && $actor->has(PermissionCatalog::STAFF_SECURITY_MANAGE),
                $dominates && $actor->has(PermissionCatalog::STAFF_ROLES_MANAGE),
            );
        }, $accounts);
    }
}
