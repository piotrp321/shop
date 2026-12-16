<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Access\AccessAudit;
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
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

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
        private AuditTrail $audit,
    ) {
    }

    /**
     * Checks the request and writes the marker of the creation in a transaction of its own, before any change in
     * Keycloak: the marker stays when a later step fails, so the key keeps its request and the unfinished account stays
     * out of reach of every other operation. Not in the security log: it changes nothing in Keycloak, the creation logs the
     * operation.
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function start(StartStaffAccountCreation $start): void
    {
        $command = $start->creation;
        [$roleIds, $permissions] = self::requested($command);
        // Access is checked before a replay too (the key belongs to the actor, the permission may be gone).
        $actor = $this->current($command->actor);
        $fingerprint = $command->fingerprint();
        $started = $this->store->creationFingerprint($command->id);
        if (null === $started) {
            $roles = $this->store->rolesByIds($roleIds);
            \count($roles) === \count($roleIds) || throw new UnknownRoles();
            $this->assertMayGive($actor, $command, self::union($roles, $permissions));
            // Refused before the key is taken, so the form sends the request again corrected with the same key. The
            // account of this key holds them when the same request, started meanwhile, created it.
            \in_array($this->accounts->idByUsername($command->username), [null, $command->id], true) || throw new StaffUsernameTaken();
            \in_array($this->accounts->idByEmail($command->email), [null, $command->id], true) || throw new StaffEmailTaken();
            $started = $this->store->startCreation($command->id, $fingerprint, $this->clock->now());
        }
        // Also after a partial failure: the key keeps the request that started it.
        $fingerprint === $started || throw new StaffCreationKeyReused();
    }

    /**
     * @return bool true when this request created the account in Keycloak (201), false for a retry of the request that
     *              did (200), also one that completes the creation after a partial failure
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
                $this->audit->noChange();

                return;
            }
            $this->accounts->update($command->staffId, $command->firstName, $command->lastName, $command->email);
            $this->record($command->staffId, AccessAudit::label($account), AccessChange::ACCOUNT_UPDATED, ['fields' => $fields]);
        });
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function changeStatus(ChangeStaffAccountStatus $command): void
    {
        $operation = $command->active ? 'activate_account' : 'deactivate_account';
        $this->log->record($command->actor->id, $operation, $command->staffId, function () use ($command): void {
            $account = $this->dominance->assert($command->actor, $command->staffId, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
            $this->accounts->setEnabled($command->staffId, $command->active);
            // The sessions end in EndStaffAccountSessions, after this transaction. The history says what was recorded
            // (an account starts active): when Keycloak changed and the transaction did not commit, the retry records
            // the change once.
            $last = $this->store->lastChange(AccessChange::STAFF, $command->staffId, [AccessChange::ACCOUNT_ACTIVATED, AccessChange::ACCOUNT_DEACTIVATED]);
            $recorded = null === $last || AccessChange::ACCOUNT_ACTIVATED === $last->action;
            if ($account->enabled !== $command->active || $recorded !== $command->active) {
                $this->record($command->staffId, AccessAudit::label($account), $command->active ? AccessChange::ACCOUNT_ACTIVATED : AccessChange::ACCOUNT_DEACTIVATED, null);
            } else {
                $this->audit->noChange();
            }
        });
    }

    #[AsMessageHandler(bus: 'command.bus')]
    public function endSessions(EndStaffAccountSessions $command): void
    {
        $this->log->record($command->actor->id, 'end_sessions', $command->staffId, function () use ($command): void {
            $this->dominance->assert($command->actor, $command->staffId, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
            $this->accounts->endSessionsOf($command->staffId);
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
            $this->record($command->staffId, AccessAudit::label($account), AccessChange::INVITATION_SENT, null);
        });
    }

    private function createAccount(CreateStaffAccount $command): bool
    {
        // StartStaffAccountCreation compared the request with the one of the key: a completed creation repeats no step.
        if (!$this->store->creationPending($command->id)) {
            $this->audit->noChange();

            return false;
        }
        [$roleIds, $permissions] = self::requested($command);
        $created = false;
        if (null === $this->existing($command->id)) {
            try {
                $this->accounts->create($command->account());
                $created = true;
            } catch (StaffUsernameTaken|StaffEmailTaken $taken) {
                // The same request sent twice at once: the other one created the account of this key.
                null !== $this->existing($command->id) || throw $taken;
            }
        }

        $actor = $this->dominance->lockFor($command->actor, PermissionCatalog::STAFF_ACCOUNTS_MANAGE);
        // Read under the lock: of the same request sent several times at once, only the first writes and invites.
        if (!$this->store->creationPending($command->id)) {
            $this->audit->noChange();

            return $created;
        }
        $roles = $this->store->rolesByIds($roleIds);
        \count($roles) === \count($roleIds) || throw new UnknownRoles();
        $this->assertMayGive($actor, $command, self::union($roles, $permissions));
        // Nobody but the creation changed the access of the account while it was pending (StaffDominance, AccessCommands).
        $access = $this->store->access($command->id);
        $this->store->saveAccess(new StaffAccess($command->id, $roleIds, $permissions, $access->version + 1), $this->clock->now());
        $this->record($command->id, AccessAudit::name($command->username, $command->firstName, $command->lastName), AccessChange::ACCOUNT_CREATED, [
            'roles' => array_values(array_map(static fn (Role $role): array => ['id' => $role->id, 'name' => $role->name], $roles)),
            'permissions' => $permissions,
        ]);
        $this->store->completeCreation($command->id, $this->clock->now());
        // Last, so only an account with its access gets an invitation; a failure rolls the access and the completion
        // back for a retry.
        $this->accounts->sendInvitation($command->id);

        return $created;
    }

    /**
     * The roles without repetitions in order and the closed set of direct permissions in the order of the catalog.
     *
     * @return array{list<string>, list<string>}
     */
    private static function requested(CreateStaffAccount $command): array
    {
        [] === PermissionCatalog::unknown($command->permissions) || throw new PermissionsNotClosed();
        $permissions = PermissionCatalog::ordered($command->permissions);
        [] === PermissionCatalog::missing($permissions) || throw new PermissionsNotClosed();
        $roleIds = array_values(array_unique($command->roleIds));
        sort($roleIds);

        return [$roleIds, $permissions];
    }

    /**
     * The actor gives roles and permissions only with staff.roles.manage, and only those within their own permissions.
     *
     * @param list<string> $given
     */
    private function assertMayGive(AccessActor $actor, CreateStaffAccount $command, array $given): void
    {
        $granting = [] !== $command->roleIds || [] !== $command->permissions;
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
     * @phpstan-impure
     */
    private function existing(string $id): ?StaffAccount
    {
        try {
            return $this->accounts->find($id);
        } catch (StaffAccountNotFound) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $after
     */
    private function record(string $staffId, string $label, string $action, ?array $after): void
    {
        $this->audit->record(AuditChange::action(AccessAudit::staff(), $staffId, $label, $action, null, $after));
    }
}
