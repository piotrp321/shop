<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Access;

use App\Backoffice\Application\Access\AccessChange;
use App\Backoffice\Application\Access\Role;
use App\Backoffice\Application\Access\StaffAccess;
use App\Backoffice\Application\Access\StaffAccessStore;
use App\Backoffice\Application\Security\PermissionCatalog;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * The roles, the access of the staff and its history through DBAL (apps/api/CLAUDE.md, "Jawne wyjątki"): the records
 * only define the schema. Every change of access runs in the transaction of command.bus after one advisory lock of the
 * transaction, so the changes are serial; they are rare, made by people in the panel.
 */
final readonly class DbalStaffAccessStore implements StaffAccessStore
{
    /** The key of the advisory lock of changes of access ("RBAC"). */
    private const int LOCK = 0x52424143;

    private const string ROLE_COLUMNS = 'r.id::text AS id, r.name, r.description, r.permissions::text AS permissions, r.version, r.created_at, r.updated_at';

    public function __construct(private Connection $connection)
    {
    }

    public function lockWrites(): void
    {
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
    }

    public function role(string $id): ?Role
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::ROLE_COLUMNS.', (SELECT count(*) FROM backoffice_staff_role sr WHERE sr.role_id = r.id) AS members
               FROM backoffice_role r WHERE r.id = :id',
            ['id' => $id],
        );

        return false === $row ? null : self::roleOf($row);
    }

    public function roles(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::ROLE_COLUMNS.', coalesce(m.members, 0) AS members
               FROM backoffice_role r
               LEFT JOIN (SELECT role_id, count(*) AS members FROM backoffice_staff_role GROUP BY role_id) m ON m.role_id = r.id
              ORDER BY lower(r.name), r.name',
        );

        return array_map(self::roleOf(...), $rows);
    }

    public function rolesByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::ROLE_COLUMNS.', 0 AS members FROM backoffice_role r WHERE r.id::text IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
        $roles = [];
        foreach ($rows as $row) {
            $role = self::roleOf($row);
            $roles[$role->id] = $role;
        }

        return $roles;
    }

    public function nameTaken(string $name, ?string $exceptId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM backoffice_role WHERE lower(name) = lower(:name) AND (CAST(:except AS uuid) IS NULL OR id <> CAST(:except AS uuid))',
            ['name' => $name, 'except' => $exceptId],
        );
    }

    public function insertRole(Role $role): void
    {
        $this->connection->insert('backoffice_role', [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => json_encode($role->permissions, \JSON_THROW_ON_ERROR),
            'version' => $role->version,
            'created_at' => $role->createdAt,
            'updated_at' => $role->updatedAt,
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE, 'updated_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function updateRole(Role $role): void
    {
        $this->connection->update('backoffice_role', [
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => json_encode($role->permissions, \JSON_THROW_ON_ERROR),
            'version' => $role->version,
            'updated_at' => $role->updatedAt,
        ], ['id' => $role->id], ['updated_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function deleteRole(string $id, \DateTimeImmutable $at): void
    {
        foreach ($this->memberIds($id) as $staffId) {
            $this->bumpAccess($staffId, $at);
        }
        // The assignments go with the role (ON DELETE CASCADE).
        $this->connection->executeStatement('DELETE FROM backoffice_role WHERE id = ?', [$id]);
    }

    public function memberIds(string $roleId): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT staff_id FROM backoffice_staff_role WHERE role_id = ? ORDER BY staff_id', [$roleId]);
    }

    public function access(string $staffId): StaffAccess
    {
        $row = $this->connection->fetchAssociative(
            'SELECT a.permissions::text AS permissions, a.version,
                    (SELECT coalesce(json_agg(sr.role_id::text ORDER BY sr.role_id), \'[]\')::text FROM backoffice_staff_role sr WHERE sr.staff_id = :staff) AS roles
               FROM (SELECT 1) one LEFT JOIN backoffice_staff_access a ON a.staff_id = :staff',
            ['staff' => $staffId],
        );
        \assert(false !== $row);

        return new StaffAccess(
            $staffId,
            self::strings($row['roles']),
            PermissionCatalog::ordered(self::strings($row['permissions'])),
            is_numeric($row['version']) ? (int) $row['version'] : 0,
        );
    }

    public function saveAccess(StaffAccess $access, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_staff_access (staff_id, permissions, version, updated_at) VALUES (:staff, :permissions, :version, :at)
             ON CONFLICT (staff_id) DO UPDATE SET permissions = EXCLUDED.permissions, version = EXCLUDED.version, updated_at = EXCLUDED.updated_at',
            ['staff' => $access->staffId, 'permissions' => json_encode($access->permissions, \JSON_THROW_ON_ERROR), 'version' => $access->version, 'at' => $at],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
        $this->connection->executeStatement('DELETE FROM backoffice_staff_role WHERE staff_id = ?', [$access->staffId]);
        if ([] !== $access->roleIds) {
            $this->connection->executeStatement(
                'INSERT INTO backoffice_staff_role (staff_id, role_id) SELECT :staff, CAST(r AS uuid) FROM unnest(CAST(:roles AS text[])) r',
                ['staff' => $access->staffId, 'roles' => '{'.implode(',', $access->roleIds).'}'],
            );
        }
    }

    public function record(AccessChange $change): void
    {
        $this->connection->insert('backoffice_access_change', [
            'id' => $change->id,
            'occurred_at' => $change->occurredAt,
            'actor_id' => $change->actorId,
            'actor_name' => $change->actorName,
            'subject_type' => $change->subjectType,
            'subject_id' => $change->subjectId,
            'action' => $change->action,
            'before' => null === $change->before ? null : json_encode($change->before, \JSON_THROW_ON_ERROR),
            'after' => null === $change->after ? null : json_encode($change->after, \JSON_THROW_ON_ERROR),
        ], ['occurred_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    public function lastChange(string $subjectType, string $subjectId, array $actions): ?AccessChange
    {
        $row = $this->connection->fetchAssociative(
            'SELECT c.id::text AS id, c.occurred_at, c.actor_id, c.actor_name, c.subject_type, c.subject_id, c.action,
                    c.before::text AS before, c.after::text AS after
               FROM backoffice_access_change c
              WHERE c.subject_type = :type AND c.subject_id = :subject AND c.action IN (:actions)
              ORDER BY c.occurred_at DESC, c.id DESC
              LIMIT 1',
            ['type' => $subjectType, 'subject' => $subjectId, 'actions' => $actions],
            ['actions' => ArrayParameterType::STRING],
        );

        return false === $row ? null : self::toChange($row);
    }

    public function creationFingerprint(string $staffId): ?string
    {
        $stored = $this->connection->fetchOne('SELECT fingerprint FROM backoffice_staff_creation WHERE staff_id = ?', [$staffId]);

        return \is_string($stored) ? $stored : null;
    }

    public function startCreation(string $staffId, string $fingerprint, \DateTimeImmutable $at): string
    {
        // Two requests with the same key at once: the second waits for the row of the first and reads it.
        $this->connection->executeStatement(
            'INSERT INTO backoffice_staff_creation (staff_id, fingerprint, started_at) VALUES (:staff, :fingerprint, :at) ON CONFLICT (staff_id) DO NOTHING',
            ['staff' => $staffId, 'fingerprint' => $fingerprint, 'at' => $at],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );

        return $this->creationFingerprint($staffId) ?? throw new \LogicException('The creation of the account has no row.');
    }

    public function creationPending(string $staffId): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM backoffice_staff_creation WHERE staff_id = ? AND completed_at IS NULL', [$staffId]);
    }

    public function pendingCreations(array $staffIds): array
    {
        if ([] === $staffIds) {
            return [];
        }
        $ids = $this->connection->fetchFirstColumn(
            'SELECT staff_id FROM backoffice_staff_creation WHERE staff_id IN (:ids) AND completed_at IS NULL',
            ['ids' => $staffIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_fill_keys(array_map(static fn (mixed $id): string => \is_string($id) ? $id : throw new \LogicException('A staff id is text.'), $ids), true);
    }

    public function completeCreation(string $staffId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE backoffice_staff_creation SET completed_at = :at WHERE staff_id = :staff AND completed_at IS NULL',
            ['staff' => $staffId, 'at' => $at],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    public function history(string $subjectType, string $subjectId, ?string $before, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id::text AS id, c.occurred_at, c.actor_id, c.actor_name, c.subject_type, c.subject_id, c.action,
                    c.before::text AS before, c.after::text AS after
               FROM backoffice_access_change c
              WHERE c.subject_type = :type AND c.subject_id = :subject
                AND (CAST(:before AS uuid) IS NULL OR (c.occurred_at, c.id) < (
                     SELECT b.occurred_at, b.id FROM backoffice_access_change b
                      WHERE b.id = CAST(:before AS uuid) AND b.subject_type = :type AND b.subject_id = :subject))
              ORDER BY c.occurred_at DESC, c.id DESC
              LIMIT :limit',
            ['type' => $subjectType, 'subject' => $subjectId, 'before' => $before, 'limit' => $limit],
            ['limit' => Types::INTEGER],
        );

        return array_map(self::toChange(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toChange(array $row): AccessChange
    {
        \assert(\is_string($row['id']) && \is_string($row['occurred_at']) && \is_string($row['actor_id']) && \is_string($row['actor_name'])
            && \is_string($row['subject_type']) && \is_string($row['subject_id']) && \is_string($row['action']));

        return new AccessChange(
            $row['id'],
            new \DateTimeImmutable($row['occurred_at']),
            $row['actor_id'],
            $row['actor_name'],
            $row['subject_type'],
            $row['subject_id'],
            $row['action'],
            self::object($row['before']),
            self::object($row['after']),
        );
    }

    private function bumpAccess(string $staffId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_staff_access (staff_id, permissions, version, updated_at) VALUES (:staff, \'[]\', 1, :at)
             ON CONFLICT (staff_id) DO UPDATE SET version = backoffice_staff_access.version + 1, updated_at = EXCLUDED.updated_at',
            ['staff' => $staffId, 'at' => $at],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function roleOf(array $row): Role
    {
        \assert(\is_string($row['id']) && \is_string($row['name']) && \is_string($row['description'])
            && \is_string($row['created_at']) && \is_string($row['updated_at']) && is_numeric($row['version']) && is_numeric($row['members']));

        return new Role(
            $row['id'],
            $row['name'],
            $row['description'],
            // A key gone from the catalog is skipped on reading (docs/features/staff-rbac/spec.md, "Semantyka").
            PermissionCatalog::ordered(self::strings($row['permissions'])),
            (int) $row['version'],
            new \DateTimeImmutable($row['created_at']),
            new \DateTimeImmutable($row['updated_at']),
            (int) $row['members'],
        );
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $json): array
    {
        $decoded = \is_string($json) ? json_decode($json, true, 4, \JSON_THROW_ON_ERROR) : [];

        return array_values(array_filter(\is_array($decoded) ? $decoded : [], \is_string(...)));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(mixed $json): ?array
    {
        if (!\is_string($json)) {
            return null;
        }
        $decoded = json_decode($json, true, 8, \JSON_THROW_ON_ERROR);

        /** @var array<string, mixed>|null */
        return \is_array($decoded) ? $decoded : null;
    }
}
