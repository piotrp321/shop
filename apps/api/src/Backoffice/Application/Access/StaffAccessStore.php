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
     * The oldest change of the subject with the action, if any.
     */
    public function firstChange(string $subjectType, string $subjectId, string $action): ?AccessChange;

    /**
     * The newest changes of the subject, older than the cursor (the id of the last one seen).
     *
     * @return list<AccessChange>
     */
    public function history(string $subjectType, string $subjectId, ?string $before, int $limit): array;
}
