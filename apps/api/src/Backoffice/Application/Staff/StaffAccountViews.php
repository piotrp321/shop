<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessRules;
use App\Backoffice\Application\Access\StaffAccessStore;
use App\Backoffice\Application\Profile\AvatarImages;
use App\Backoffice\Application\Profile\StaffProfiles;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;

/**
 * The accounts of a page with their roles, their avatars and the flags of the actor, from one query of the permissions,
 * one of the avatars and one of the unfinished creations for the whole page. An account whose creation is not completed
 * takes no operation of the actor (docs/features/staff-admin/spec.md, "Zakładanie konta").
 */
final readonly class StaffAccountViews
{
    public function __construct(
        private StaffPermissionsSource $permissions,
        private StaffProfiles $profiles,
        private AvatarImages $avatars,
        private StaffAccessStore $store,
    ) {
    }

    /**
     * @param list<StaffAccount>                     $accounts
     * @param array<string, StaffPermissionSet>|null $sets     already read for the accounts, by id
     *
     * @return list<StaffAccountView>
     */
    public function of(array $accounts, AccessActor $actor, ?array $sets = null): array
    {
        $ids = array_map(static fn (StaffAccount $account): string => $account->id, $accounts);
        $sets ??= $this->permissions->ofMany($ids);
        $avatarKeys = [] === $ids ? [] : $this->profiles->avatarKeys($ids);
        $pending = $this->store->pendingCreations($ids);

        return array_map(function (StaffAccount $account) use ($sets, $avatarKeys, $pending, $actor): StaffAccountView {
            $set = $sets[$account->id] ?? StaffPermissionSet::none();
            $dominates = !isset($pending[$account->id]) && AccessRules::canManageStaff($actor, $account->id, $account->superAdmin, $set->permissions);
            $avatarKey = $avatarKeys[$account->id] ?? null;

            return new StaffAccountView(
                $account,
                $account->superAdmin ? [] : $set->roles,
                null === $avatarKey ? null : $this->avatars->view($avatarKey),
                $dominates && $actor->has(PermissionCatalog::STAFF_SECURITY_MANAGE),
                $dominates && $actor->has(PermissionCatalog::STAFF_ROLES_MANAGE),
                $dominates && $actor->has(PermissionCatalog::STAFF_ACCOUNTS_MANAGE),
            );
        }, $accounts);
    }
}
