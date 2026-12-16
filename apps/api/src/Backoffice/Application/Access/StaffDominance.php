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
 * The rule of dominance for an operation on the account of a staff member (the reset of TOTP, the exemption from it, a
 * change of the account, its (de)activation, an invitation): the actor still has the permission of the operation, and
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
     * @return StaffAccount the target as read under the lock
     *
     * @throws AccessChangeForbidden|StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function assert(AccessActor $actor, string $staffId, string $permission = PermissionCatalog::STAFF_SECURITY_MANAGE): StaffAccount
    {
        $actor = $this->lockFor($actor, $permission);
        // An account whose creation through the panel is not completed is changed only by that creation: until then it
        // has no access of its own, so anyone with the permission would dominate it (docs/features/staff-admin/spec.md).
        $this->store->creationPending($staffId) && throw new StaffAccountNotFound();
        // Read under the lock, so two changes of one account at once see each other's result.
        $account = $this->accounts->find($staffId);
        AccessRules::assertCanManageStaff($actor, $staffId, $account->superAdmin, $this->permissions->of($staffId)->permissions);

        return $account;
    }

    /**
     * Takes the lock of changes of access and reads the permissions of the actor again under it.
     *
     * @throws AccessChangeForbidden when the actor no longer has the permission
     */
    public function lockFor(AccessActor $actor, string $permission): AccessActor
    {
        $this->store->lockWrites();
        $actor = $actor->superAdmin ? $actor : $actor->withPermissions($this->permissions->of($actor->id)->permissions);
        $actor->superAdmin || $actor->has($permission) || throw new AccessChangeForbidden();

        return $actor;
    }
}
