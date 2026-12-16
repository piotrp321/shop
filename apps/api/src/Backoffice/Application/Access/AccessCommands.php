<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * The changes of roles and of the access of staff members (docs/features/staff-rbac/spec.md). Each one asks Keycloak
 * about its target first (outside any lock), then takes the lock of changes of access, checks the version and the
 * dominance of the actor on the state under the lock, writes and records the change in the same transaction.
 */
final readonly class AccessCommands
{
    public function __construct(
        private StaffAccessStore $store,
        private StaffPermissionsSource $permissions,
        private StaffAccounts $accounts,
        private ClockInterface $clock,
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
        $this->record($actor, AccessChange::ROLE, $role->id, AccessChange::ROLE_CREATED, null, $role->snapshot());
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function change(ChangeRole $command): void
    {
        $permissions = self::closed($command->permissions);
        $actor = $this->lockFor($command->actor);
        $role = $this->store->role($command->id) ?? throw new RoleNotFound();
        $role->version === $command->expectedVersion || throw new RoleModifiedConcurrently();
        AccessRules::assertCanManageRole($actor, $role->permissions, $permissions);
        $this->store->nameTaken($command->name, $role->id) && throw new RoleNameTaken();
        $changed = new Role($role->id, $command->name, $command->description, $permissions, $role->version + 1, $role->createdAt, $this->clock->now());
        if ($changed->snapshot() === $role->snapshot()) {
            return;
        }
        $this->store->updateRole($changed);
        $this->record($actor, AccessChange::ROLE, $role->id, AccessChange::ROLE_CHANGED, $role->snapshot(), $changed->snapshot());
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function delete(DeleteRole $command): void
    {
        $actor = $this->lockFor($command->actor);
        $role = $this->store->role($command->id) ?? throw new RoleNotFound();
        $role->version === $command->expectedVersion || throw new RoleModifiedConcurrently();
        AccessRules::assertCanManageRole($actor, $role->permissions);
        $members = $this->store->memberIds($role->id);
        $this->store->deleteRole($role->id, $this->clock->now());
        $this->record($actor, AccessChange::ROLE, $role->id, AccessChange::ROLE_DELETED, $role->snapshot() + ['memberCount' => \count($members)], null);
        foreach ($members as $staffId) {
            $this->record($actor, AccessChange::STAFF, $staffId, AccessChange::MEMBER_REMOVED, ['role' => self::ref($role)], null);
        }
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function addMember(AddRoleMember $command): void
    {
        $superAdmin = $this->accounts->find($command->staffId)->superAdmin;
        $actor = $this->lockFor($command->actor);
        $this->assertCreated($command->staffId);
        $role = $this->store->role($command->roleId) ?? throw new RoleNotFound();
        $access = $this->store->access($command->staffId);
        if (\in_array($role->id, $access->roleIds, true)) {
            return;
        }
        $this->changeMembership($actor, $superAdmin, $access, [...$access->roleIds, $role->id], $role, AccessChange::MEMBER_ADDED);
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function removeMember(RemoveRoleMember $command): void
    {
        try {
            $superAdmin = $this->accounts->find($command->staffId)->superAdmin;
        } catch (StaffAccountNotFound) {
            // An account removed from Keycloak keeps no access; its assignment may still go.
            $superAdmin = false;
        }
        $actor = $this->lockFor($command->actor);
        $this->assertCreated($command->staffId);
        $role = $this->store->role($command->roleId) ?? throw new RoleNotFound();
        $access = $this->store->access($command->staffId);
        if (!\in_array($role->id, $access->roleIds, true)) {
            return;
        }
        $roleIds = array_values(array_diff($access->roleIds, [$role->id]));
        $this->changeMembership($actor, $superAdmin, $access, $roleIds, $role, AccessChange::MEMBER_REMOVED);
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function changeAccess(ChangeStaffAccess $command): void
    {
        $permissions = self::closed($command->permissions);
        $superAdmin = $this->accounts->find($command->staffId)->superAdmin;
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
            return;
        }
        $this->store->saveAccess(new StaffAccess($command->staffId, $roleIds, $permissions, $access->version + 1), $this->clock->now());
        $this->record($actor, AccessChange::STAFF, $command->staffId, AccessChange::ACCESS_CHANGED,
            $this->accessSnapshot($access->roleIds, $access->permissions),
            ['roles' => array_values(array_map(self::ref(...), $roles)), 'permissions' => $permissions],
        );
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
    private function changeMembership(AccessActor $actor, bool $superAdmin, StaffAccess $access, array $roleIds, Role $role, string $action): void
    {
        sort($roleIds);
        $before = $this->permissions->of($access->staffId)->permissions;
        $after = self::union($this->store->rolesByIds($roleIds), $access->permissions);
        AccessRules::assertCanManageRole($actor, $role->permissions);
        AccessRules::assertCanManageStaff($actor, $access->staffId, $superAdmin, $before, $after);
        $this->store->saveAccess(new StaffAccess($access->staffId, $roleIds, $access->permissions, $access->version + 1), $this->clock->now());
        // The role is what the member gained (after) or lost (before).
        $entry = ['role' => self::ref($role)];
        AccessChange::MEMBER_ADDED === $action
            ? $this->record($actor, AccessChange::STAFF, $access->staffId, $action, null, $entry)
            : $this->record($actor, AccessChange::STAFF, $access->staffId, $action, $entry, null);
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
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function record(AccessActor $actor, string $subjectType, string $subjectId, string $action, ?array $before, ?array $after): void
    {
        $this->store->record(new AccessChange(
            Uuid::v7()->toRfc4122(),
            $this->clock->now(),
            $actor->id,
            $actor->name,
            $subjectType,
            $subjectId,
            $action,
            $before,
            $after,
        ));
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
