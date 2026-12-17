<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The changes of roles and of the access of staff members (docs/features/staff-rbac/spec.md). Each one asks Keycloak
 * about its target first (outside any lock), then takes the lock of changes of access, checks the version and the
 * dominance of the actor on the state under the lock, writes and records the change in the audit trail in the same
 * transaction (docs/features/audit-log/spec.md, "Istniejące historie").
 */
final readonly class AccessCommands
{
    public function __construct(
        private StaffAccessStore $store,
        private StaffPermissionsSource $permissions,
        private StaffAccounts $accounts,
        private ClockInterface $clock,
        private AuditTrail $audit,
    ) {
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function create(CreateRole $command): void
    {
        $permissions = self::closed($command->permissions);
        $actor = $this->lockFor($command->actor);
        AccessRules::assertCanManageRole($actor, $permissions);
        $this->store->nameTaken($command->name, null) && throw new RoleNameTaken();
        $now = $this->clock->now();
        $role = new Role($command->id, $command->name, $command->description, $permissions, 1, $now, $now);
        $this->store->insertRole($role);
        $this->audit->record(AuditChange::action(AccessAudit::role(), $role->id, $role->name, AccessChange::ROLE_CREATED, null, $role->snapshot()));
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function change(ChangeRole $command): void
    {
        $permissions = self::closed($command->permissions);
        $actor = $this->lockFor($command->actor);
        $role = $this->store->role($command->id) ?? throw new RoleNotFound();
        $role->version === $command->expectedVersion || throw new RoleModifiedConcurrently();
        AccessRules::assertCanManageRole($actor, $role->permissions, $permissions, ...AccessRules::memberSets($actor, $role->id, $this->store, $this->permissions));
        $this->store->nameTaken($command->name, $role->id) && throw new RoleNameTaken();
        $changed = new Role($role->id, $command->name, $command->description, $permissions, $role->version + 1, $role->createdAt, $this->clock->now());
        if ($changed->snapshot() === $role->snapshot()) {
            $this->audit->noChange();

            return;
        }
        $this->store->updateRole($changed);
        $this->audit->record(AuditChange::action(AccessAudit::role(), $role->id, $changed->name, AccessChange::ROLE_CHANGED, $role->snapshot(), $changed->snapshot()));
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function delete(DeleteRole $command): void
    {
        $labels = $this->memberLabels($command->id);
        $actor = $this->lockFor($command->actor);
        $role = $this->store->role($command->id) ?? throw new RoleNotFound();
        $role->version === $command->expectedVersion || throw new RoleModifiedConcurrently();
        AccessRules::assertCanManageRole($actor, $role->permissions, ...AccessRules::memberSets($actor, $role->id, $this->store, $this->permissions));
        $members = $this->store->memberIds($role->id);
        $this->store->deleteRole($role->id, $this->clock->now());
        $this->audit->record(AuditChange::action(AccessAudit::role(), $role->id, $role->name, AccessChange::ROLE_DELETED, $role->snapshot() + ['memberCount' => \count($members)]));
        foreach ($members as $staffId) {
            $this->audit->record(AuditChange::action(AccessAudit::staff(), $staffId, $labels[$staffId] ?? null, AccessChange::MEMBER_REMOVED, ['role' => self::ref($role)]));
        }
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function addMember(AddRoleMember $command): void
    {
        $account = $this->accounts->find($command->staffId);
        $actor = $this->lockFor($command->actor);
        $this->assertCreated($command->staffId);
        $role = $this->store->role($command->roleId) ?? throw new RoleNotFound();
        $access = $this->store->access($command->staffId);
        if (\in_array($role->id, $access->roleIds, true)) {
            $this->audit->noChange();

            return;
        }
        $this->changeMembership($actor, $account->superAdmin, AccessAudit::label($account), $access, [...$access->roleIds, $role->id], $role, AccessChange::MEMBER_ADDED);
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function removeMember(RemoveRoleMember $command): void
    {
        try {
            $account = $this->accounts->find($command->staffId);
        } catch (StaffAccountNotFound) {
            // An account removed from Keycloak keeps no access; its assignment may still go.
            $account = null;
        }
        $actor = $this->lockFor($command->actor);
        $this->assertCreated($command->staffId);
        $role = $this->store->role($command->roleId) ?? throw new RoleNotFound();
        $access = $this->store->access($command->staffId);
        if (!\in_array($role->id, $access->roleIds, true)) {
            $this->audit->noChange();

            return;
        }
        $roleIds = array_values(array_diff($access->roleIds, [$role->id]));
        $this->changeMembership($actor, null !== $account && $account->superAdmin, null === $account ? null : AccessAudit::label($account), $access, $roleIds, $role, AccessChange::MEMBER_REMOVED);
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function changeAccess(ChangeStaffAccess $command): void
    {
        $permissions = self::closed($command->permissions);
        $account = $this->accounts->find($command->staffId);
        $superAdmin = $account->superAdmin;
        $actor = $this->lockFor($command->actor);
        $this->assertCreated($command->staffId);
        $access = $this->store->access($command->staffId);
        $access->version === $command->expectedVersion || throw new StaffAccessModifiedConcurrently();
        $roleIds = array_values(array_unique($command->roleIds));
        sort($roleIds);
        $roles = $this->store->rolesByIds($roleIds);
        \count($roles) === \count($roleIds) || throw new UnknownRoles();
        $after = self::union($roles, $permissions);
        $before = $this->permissions->of($command->staffId)->permissions;
        AccessRules::assertCanManageStaff($actor, $command->staffId, $superAdmin, $before, $after);
        if ($roleIds === $access->roleIds && $permissions === $access->permissions) {
            $this->audit->noChange();

            return;
        }
        $this->store->saveAccess(new StaffAccess($command->staffId, $roleIds, $permissions, $access->version + 1), $this->clock->now());
        $this->audit->record(AuditChange::action(AccessAudit::staff(), $command->staffId, AccessAudit::label($account), AccessChange::ACCESS_CHANGED,
            $this->accessSnapshot($access->roleIds, $access->permissions),
            ['roles' => array_values(array_map(self::ref(...), $roles)), 'permissions' => $permissions],
        ));
    }

    /**
     * The labels of the members of a role for the entries of its deletion, read from Keycloak before the lock: the deletion
     * does not wait for Keycloak, so a member without a label (added meanwhile, removed from Keycloak, Keycloak not
     * available) gets its entry without one.
     *
     * @return array<string, string> the label by the id of the account
     */
    private function memberLabels(string $roleId): array
    {
        if ([] === $this->store->memberIds($roleId)) {
            return [];
        }
        try {
            $people = $this->accounts->directory();
        } catch (StaffDirectoryUnavailable) {
            return [];
        }
        $labels = [];
        foreach ($people as $person) {
            $labels[$person->id] = AccessAudit::name($person->username, $person->firstName, $person->lastName);
        }

        return $labels;
    }

    /**
     * Takes the lock of changes of access and reads the permissions of the actor again under it: a change of their own
     * roles committed meanwhile bounds what they may give (docs/features/staff-rbac/spec.md, "Współbieżność").
     *
     * @throws AccessChangeForbidden when the actor no longer may manage roles
     */
    private function lockFor(AccessActor $actor): AccessActor
    {
        $this->store->lockWrites();
        $actor = $actor->superAdmin ? $actor : $actor->withPermissions($this->permissions->of($actor->id)->permissions);
        $actor->superAdmin || $actor->has(PermissionCatalog::STAFF_ROLES_MANAGE) || throw new AccessChangeForbidden();

        return $actor;
    }

    /**
     * An account whose creation through the panel is not completed gets its access only from that creation
     * (docs/features/staff-admin/spec.md, "Zakładanie konta"). Under the lock, as the creation completes under it.
     */
    private function assertCreated(string $staffId): void
    {
        $this->store->creationPending($staffId) && throw new StaffAccountNotFound();
    }

    /**
     * @param list<string> $roleIds
     */
    private function changeMembership(AccessActor $actor, bool $superAdmin, ?string $label, StaffAccess $access, array $roleIds, Role $role, string $action): void
    {
        sort($roleIds);
        $before = $this->permissions->of($access->staffId)->permissions;
        $after = self::union($this->store->rolesByIds($roleIds), $access->permissions);
        AccessRules::assertCanManageRole($actor, $role->permissions);
        AccessRules::assertCanManageStaff($actor, $access->staffId, $superAdmin, $before, $after);
        $this->store->saveAccess(new StaffAccess($access->staffId, $roleIds, $access->permissions, $access->version + 1), $this->clock->now());
        // The role is what the member gained (after) or lost (before).
        $entry = ['role' => self::ref($role)];
        $this->audit->record(AccessChange::MEMBER_ADDED === $action
            ? AuditChange::action(AccessAudit::staff(), $access->staffId, $label, $action, null, $entry)
            : AuditChange::action(AccessAudit::staff(), $access->staffId, $label, $action, $entry));
    }

    /**
     * @param list<string> $roleIds
     * @param list<string> $permissions
     *
     * @return array{roles: list<array{id: string, name: string}>, permissions: list<string>}
     */
    private function accessSnapshot(array $roleIds, array $permissions): array
    {
        return ['roles' => array_values(array_map(self::ref(...), $this->store->rolesByIds($roleIds))), 'permissions' => $permissions];
    }

    /**
     * Every stored set is closed by itself (docs/features/staff-rbac/spec.md, "Semantyka").
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    private static function closed(array $permissions): array
    {
        [] === PermissionCatalog::unknown($permissions) || throw new PermissionsNotClosed();
        $permissions = PermissionCatalog::ordered($permissions);
        [] === PermissionCatalog::missing($permissions) || throw new PermissionsNotClosed();

        return $permissions;
    }

    /**
     * @param array<string, Role> $roles
     * @param list<string>        $direct
     *
     * @return list<string>
     */
    private static function union(array $roles, array $direct): array
    {
        $all = $direct;
        foreach ($roles as $role) {
            array_push($all, ...$role->permissions);
        }

        return PermissionCatalog::ordered($all);
    }

    /**
     * @return array{id: string, name: string}
     */
    private static function ref(Role $role): array
    {
        return ['id' => $role->id, 'name' => $role->name];
    }
}
