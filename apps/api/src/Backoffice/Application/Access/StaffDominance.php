<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;

/**
 * The rule of dominance for an operation on the account of a staff member (the reset of TOTP, the exemption from it):
 * the target is no superadministrator, not the actor, and has no permission the actor lacks
 * (docs/features/staff-rbac/spec.md, "Reguła przewagi"). Takes the lock of changes of access, so the permissions of
 * the target cannot grow until the transaction ends; the permissions of the actor are read again under it.
 */
final readonly class StaffDominance
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffAccessStore $store,
        private StaffPermissionsSource $permissions,
    ) {
    }

    /**
     * @return StaffAccount the target as read before the lock
     *
     * @throws AccessChangeForbidden|StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function assert(AccessActor $actor, string $staffId): StaffAccount
    {
        $account = $this->accounts->find($staffId);
        $superAdmin = $account->superAdmin;
        $this->store->lockWrites();
        $actor = $actor->superAdmin ? $actor : $actor->withPermissions($this->permissions->of($actor->id)->permissions);
        $actor->superAdmin || $actor->has(PermissionCatalog::STAFF_SECURITY_MANAGE) || throw new AccessChangeForbidden();
        AccessRules::assertCanManageStaff($actor, $staffId, $superAdmin, $this->permissions->of($staffId)->permissions);

        return $account;
    }
}
