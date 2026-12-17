<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use App\Backoffice\Application\Staff\StaffPerson;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The reads of roles and access (docs/features/staff-rbac/spec.md, "Kontrakt API"). The flags canManage say what
 * the actor may change now by the rule of dominance; the commands check it again under the lock.
 */
final readonly class AccessQueries
{
    public function __construct(
        private StaffAccessStore $store,
        private StaffPermissionsSource $permissions,
        private StaffAccounts $accounts,
    ) {
    }

    /**
     * @return list<RoleView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function roles(ListRoles $query): array
    {
        $accounts = $this->accountIds();

        return array_map(fn (Role $role): RoleView => $this->view($this->counted($role, $accounts), $query->actor), $this->store->roles());
    }

    #[AsMessageHandler(bus: 'query.bus')]
    public function role(GetRole $query): RoleView
    {
        $role = $this->store->role($query->id) ?? throw new RoleNotFound();

        return $this->view($this->counted($role, $this->accountIds()), $query->actor);
    }

    /**
     * The members are a few hundred at most: the accounts of the realm are read once and paged in memory.
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function members(ListRoleMembers $query): RoleMemberPage
    {
        $role = $this->store->role($query->roleId) ?? throw new RoleNotFound();
        $memberIds = array_flip($this->store->memberIds($role->id));
        $search = null === $query->search ? null : mb_strtolower($query->search);
        $matching = array_values(array_filter(
            $this->accounts->directory(),
            static fn (StaffPerson $person): bool => isset($memberIds[$person->id]) && (null === $search || [] !== array_filter(
                [$person->username, $person->firstName, $person->lastName, $person->email],
                static fn (?string $text): bool => null !== $text && str_contains(mb_strtolower($text), $search),
            )),
        ));
        usort($matching, static fn (StaffPerson $a, StaffPerson $b): int => $a->username <=> $b->username);
        $page = \array_slice($matching, ($query->page - 1) * $query->perPage, $query->perPage);

        $manageRole = $this->canManageRole($query->actor, $role->permissions);
        $sets = $manageRole ? $this->permissions->ofMany(array_map(static fn (StaffPerson $p): string => $p->id, $page)) : [];
        $superAdmins = $manageRole && [] !== $page ? array_flip($this->accounts->superAdminIds()) : [];
        $items = [];
        foreach ($page as $person) {
            $items[] = new RoleMember($person, $manageRole && AccessRules::canManageStaff(
                $query->actor,
                $person->id,
                isset($superAdmins[$person->id]),
                $sets[$person->id]->permissions,
            ));
        }

        return new RoleMemberPage($items, \count($matching));
    }

    #[AsMessageHandler(bus: 'query.bus')]
    public function access(GetStaffAccess $query): StaffAccessView
    {
        $superAdmin = $this->accounts->find($query->staffId)->superAdmin;
        $access = $this->store->access($query->staffId);
        $roles = $this->store->rolesByIds($access->roleIds);
        uasort($roles, static fn (Role $a, Role $b): int => [mb_strtolower($a->name), $a->name] <=> [mb_strtolower($b->name), $b->name]);

        $sources = [];
        if ($superAdmin) {
            foreach (PermissionCatalog::all() as $key) {
                $sources[$key][] = ['type' => 'superadmin'];
            }
        }
        foreach ($roles as $role) {
            foreach ($role->permissions as $key) {
                $sources[$key][] = ['type' => 'role', 'roleId' => $role->id, 'roleName' => $role->name];
            }
        }
        foreach ($access->permissions as $key) {
            $sources[$key][] = ['type' => 'direct'];
        }
        $effective = [];
        foreach (PermissionCatalog::ordered(array_keys($sources)) as $key) {
            $effective[] = ['key' => $key, 'sources' => $sources[$key]];
        }

        return new StaffAccessView(
            $superAdmin,
            array_map(static fn (Role $role): string => $role->name, $roles),
            PermissionCatalog::ordered($access->permissions),
            $effective,
            $access->version,
            $query->actor->has(PermissionCatalog::STAFF_ROLES_MANAGE)
                // AccessCommands refuses an account whose creation is not completed.
                && !$this->store->creationPending($query->staffId)
                && AccessRules::canManageStaff($query->actor, $query->staffId, $superAdmin, $this->permissions->of($query->staffId)->permissions),
        );
    }

    /**
     * @return list<AccessChange>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function history(GetAccessHistory $query): array
    {
        return $this->store->history($query->subjectType, $query->subjectId, $query->before, $query->limit);
    }

    /**
     * The ids of the staff accounts of the realm (the directory the list of members reads).
     *
     * @return array<string, true>
     */
    private function accountIds(): array
    {
        return array_fill_keys(array_map(static fn (StaffPerson $person): string => $person->id, $this->accounts->directory()), true);
    }

    /**
     * The role with the number of its members that have an account: an assignment of an account removed from Keycloak
     * stays in the database, and the list of members (members()) shows only accounts of the directory, so the number
     * counts the same people as the list.
     *
     * @param array<string, true> $accounts
     */
    private function counted(Role $role, array $accounts): Role
    {
        $count = \count(array_filter($this->store->memberIds($role->id), static fn (string $id): bool => isset($accounts[$id])));

        return new Role($role->id, $role->name, $role->description, $role->permissions, $role->version, $role->createdAt, $role->updatedAt, $count);
    }

    private function view(Role $role, AccessActor $actor): RoleView
    {
        // A change or a deletion of the role needs the dominance over its members too (AccessCommands).
        return new RoleView($role, $this->canManageRole($actor, $role->permissions)
            && AccessRules::canManageRole($actor, ...AccessRules::memberSets($actor, $role->id, $this->store, $this->permissions)));
    }

    /**
     * @param list<string> $permissions
     */
    private function canManageRole(AccessActor $actor, array $permissions): bool
    {
        return $actor->has(PermissionCatalog::STAFF_ROLES_MANAGE) && AccessRules::canManageRole($actor, $permissions);
    }
}
