<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The roles, the access of the staff members and its history (docs/features/staff-rbac/spec.md). The writes run in the
 * transaction of command.bus after lockWrites(), which serializes every change of access, so a check of dominance and
 * the write it allows see the same state.
 */
interface StaffAccessStore
{
    public function lockWrites(): void;

    public function role(string $id): ?Role;

    /**
     * @return list<Role> every role with the number of its members, by name
     */
    public function roles(): array;

    /**
     * @param list<string> $ids
     *
     * @return array<string, Role> the existing ones of the ids, id => role
     */
    public function rolesByIds(array $ids): array;

    public function nameTaken(string $name, ?string $exceptId): bool;

    public function insertRole(Role $role): void;

    /** Writes the role at its version; the caller checked the version under lockWrites(). */
    public function updateRole(Role $role): void;

    /**
     * Removes the role and its assignments; the version of the access of each member goes up.
     */
    public function deleteRole(string $id, \DateTimeImmutable $at): void;

    /**
     * @return list<string> the staff ids of the members
     */
    public function memberIds(string $roleId): array;

    public function access(string $staffId): StaffAccess;

    /** Writes the roles and the direct permissions of the staff member at the version of the access given. */
    public function saveAccess(StaffAccess $access, \DateTimeImmutable $at): void;

    public function record(AccessChange $change): void;

    /**
     * The newest change of the subject with one of the actions, if any.
     *
     * @param list<string> $actions
     */
    public function lastChange(string $subjectType, string $subjectId, array $actions): ?AccessChange;

    /**
     * The fingerprint of the request that started the creation of the account, null when none did.
     */
    public function creationFingerprint(string $staffId): ?string;

    /**
     * Starts the creation of the account with the fingerprint of its request, unless it was started already, and gives
     * the fingerprint of the creation of the account. Committed with the transaction of the caller.
     */
    public function startCreation(string $staffId, string $fingerprint, \DateTimeImmutable $at): string;

    /**
     * Whether the account was started through the panel and its creation is not completed: nobody but the creation
     * changes it until then.
     *
     * @phpstan-impure
     */
    public function creationPending(string $staffId): bool;

    /**
     * Of the given accounts, those whose creation through the panel is not completed (one query for a page).
     *
     * @param list<string> $staffIds
     *
     * @return array<string, true> by id
     */
    public function pendingCreations(array $staffIds): array;

    public function completeCreation(string $staffId, \DateTimeImmutable $at): void;

    /**
     * The newest changes of the subject, older than the cursor (the id of the last one seen).
     *
     * @return list<AccessChange>
     */
    public function history(string $subjectType, string $subjectId, ?string $before, int $limit): array;
}
