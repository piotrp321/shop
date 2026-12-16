<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\AccessChangeForbidden;
use App\Backoffice\Application\Access\AccessRules;
use App\Backoffice\Application\Access\PermissionsNotClosed;
use App\Backoffice\Application\Access\Role;
use App\Backoffice\Application\Access\StaffAccess;
use App\Backoffice\Application\Access\StaffAccessStore;
use App\Backoffice\Application\Access\StaffDominance;
use App\Backoffice\Application\Access\UnknownRoles;
use App\Backoffice\Application\Port\StaffAccounts;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * The life cycle of the staff accounts (docs/features/staff-admin/spec.md): Keycloak first, then the access and the
 * history in the transaction of command.bus, under the lock of changes of access. Every operation on an existing account
 * needs the dominance of the actor over it (StaffDominance) and is logged (StaffSecurityLog). The history names what
 * changed, never a name or an address (D1).
 */
final readonly class StaffAccountCommands
{
    public function __construct(
        private StaffAccounts $accounts,
        private StaffAccessStore $store,
        private StaffPermissionsSource $permissions,
        private StaffDominance $dominance,
        private StaffSecurityLog $log,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool true when this request created the account, false for a retry of a request that did
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function create(CreateStaffAccount $command): bool
    {
        $created = false;
        $this->log->record($command->actor->id, 'create_account', $command->id, function () use ($command, &$created): void {
            $created = $this->createAccount($command);
        });

        return $created;
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function update(UpdateStaffAccount $command): void
    {
        $this->log->record($command->actor->id, 'update_account', $command->staffId, function () use ($command): void {
            // The dominance first: who may not change the account learns nothing of the addresses of others.
            $account = $this->dominance->assert($command->actor, $command->staffId, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
            if (null !== $command->email && !\in_array($this->accounts->idByEmail($command->email), [null, $command->staffId], true)) {
                throw new StaffEmailTaken();
            }
            $fields = array_keys(array_filter([
                'firstName' => $account->firstName !== $command->firstName,
                'lastName' => $account->lastName !== $command->lastName,
                'email' => mb_strtolower($account->email ?? '') !== mb_strtolower($command->email ?? ''),
            ]));
            if ([] === $fields) {
                return;
            }
            $this->accounts->update($command->staffId, $command->firstName, $command->lastName, $command->email);
            $this->record($command->actor, $command->staffId, AccessChange::ACCOUNT_UPDATED, ['fields' => $fields]);
        });
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function changeStatus(ChangeStaffAccountStatus $command): void
    {
        $operation = $command->active ? 'activate_account' : 'deactivate_account';
        $this->log->record($command->actor->id, $operation, $command->staffId, function () use ($command): void {
            $account = $this->dominance->assert($command->actor, $command->staffId, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
            $this->accounts->setEnabled($command->staffId, $command->active);
            if (!$command->active) {
                // Also when it was disabled already: a retry after a failure of the logout ends the sessions.
                $this->accounts->endSessionsOf($command->staffId);
            }
            if ($account->enabled !== $command->active) {
                $this->record($command->actor, $command->staffId, $command->active ? AccessChange::ACCOUNT_ACTIVATED : AccessChange::ACCOUNT_DEACTIVATED, null);
            }
        });
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function sendInvitation(SendStaffInvitation $command): void
    {
        $this->log->record($command->actor->id, 'send_invitation', $command->staffId, function () use ($command): void {
            $account = $this->dominance->assert($command->actor, $command->staffId, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
            $account->enabled || throw StaffInvitationImpossible::inactive();
            null !== $account->email || throw StaffInvitationImpossible::withoutEmail();
            $this->accounts->sendInvitation($command->staffId);
            $this->record($command->actor, $command->staffId, AccessChange::INVITATION_SENT, null);
        });
    }

    private function createAccount(CreateStaffAccount $command): bool
    {
        $granting = [] !== $command->roleIds || [] !== $command->permissions;
        [] === PermissionCatalog::unknown($command->permissions) || throw new PermissionsNotClosed();
        $permissions = PermissionCatalog::ordered($command->permissions);
        [] === PermissionCatalog::missing($permissions) || throw new PermissionsNotClosed();
        $roleIds = array_values(array_unique($command->roleIds));
        sort($roleIds);
        // Access is checked before a replay too (the key belongs to the actor, the permission may be gone).
        $current = $this->current($command->actor);

        $existing = $this->existing($command->id);
        if (null === $existing) {
            // Outside the lock (no Keycloak call under it): the access given is checked again under it below.
            $roles = $this->store->rolesByIds($roleIds);
            \count($roles) === \count($roleIds) || throw new UnknownRoles();
            $this->assertMayGive($current, $granting, self::union($roles, $permissions));
            null === $this->accounts->idByUsername($command->username) || throw new StaffUsernameTaken();
            null === $this->accounts->idByEmail($command->email) || throw new StaffEmailTaken();
            try {
                $this->accounts->create($command->account());
            } catch (StaffUsernameTaken|StaffEmailTaken $taken) {
                // The same request sent twice at once: the other one created the account of this key.
                $existing = $this->existing($command->id) ?? throw $taken;
            }
        }
        if (null !== $existing) {
            $this->sameAccount($existing, $command) || throw new StaffCreationKeyReused();
        }

        $actor = $this->dominance->lockFor($command->actor, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
        // Read under the lock: of the same request sent several times at once, only the first writes and invites.
        $done = $this->store->firstChange(AccessChange::STAFF, $command->id, AccessChange::ACCOUNT_CREATED);
        if (null !== $done) {
            self::sameAccess($done, $roleIds, $permissions) || throw new StaffCreationKeyReused();

            return false;
        }

        $roles = $this->store->rolesByIds($roleIds);
        \count($roles) === \count($roleIds) || throw new UnknownRoles();
        $this->assertMayGive($actor, $granting, self::union($roles, $permissions));
        $access = $this->store->access($command->id);
        $this->store->saveAccess(new StaffAccess($command->id, $roleIds, $permissions, $access->version + 1), $this->clock->now());
        $this->record($actor, $command->id, AccessChange::ACCOUNT_CREATED, [
            'roles' => array_values(array_map(static fn (Role $role): array => ['id' => $role->id, 'name' => $role->name], $roles)),
            'permissions' => $permissions,
        ]);
        // Last, so only an account with its access gets an invitation; a failure rolls the access back for a retry.
        $this->accounts->sendInvitation($command->id);

        return null === $existing;
    }

    /**
     * The actor gives roles and permissions only with staff.roles.manage, and only those within their own permissions.
     *
     * @param list<string> $given
     */
    private function assertMayGive(AccessActor $actor, bool $granting, array $given): void
    {
        if ($granting && !$actor->superAdmin && !$actor->has(PermissionCatalog::STAFF_ROLES_MANAGE)) {
            throw new AccessChangeForbidden();
        }
        AccessRules::assertCanManageRole($actor, $given);
    }

    private function current(AccessActor $actor): AccessActor
    {
        $actor = $actor->superAdmin ? $actor : $actor->withPermissions($this->permissions->of($actor->id)->permissions);
        $actor->superAdmin || $actor->has(PermissionCatalog::STAFF_ACCOUNTS_MANAGE) || throw new AccessChangeForbidden();

        return $actor;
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
     * The access given by the request that created the account is the one asked for again.
     *
     * @param list<string> $roleIds
     * @param list<string> $permissions
     */
    private static function sameAccess(AccessChange $created, array $roleIds, array $permissions): bool
    {
        $after = $created->after ?? [];
        $given = [];
        foreach (\is_array($after['roles'] ?? null) ? $after['roles'] : [] as $role) {
            $given[] = \is_array($role) && \is_string($role['id'] ?? null) ? $role['id'] : '';
        }
        sort($given);

        return $given === $roleIds && ($after['permissions'] ?? null) === $permissions;
    }

    private function existing(string $id): ?StaffAccount
    {
        try {
            return $this->accounts->find($id);
        } catch (StaffAccountNotFound) {
            return null;
        }
    }

    private static function sameAccount(StaffAccount $account, CreateStaffAccount $command): bool
    {
        return mb_strtolower($account->username) === mb_strtolower($command->username)
            && $account->firstName === $command->firstName
            && $account->lastName === $command->lastName
            && mb_strtolower($account->email ?? '') === mb_strtolower($command->email);
    }

    /**
     * @param array<string, mixed>|null $after
     */
    private function record(AccessActor $actor, string $staffId, string $action, ?array $after): void
    {
        $this->store->record(new AccessChange(
            Uuid::v7()->toRfc4122(),
            $this->clock->now(),
            $actor->id,
            $actor->name,
            AccessChange::STAFF,
            $staffId,
            $action,
            null,
            $after,
        ));
    }
}
