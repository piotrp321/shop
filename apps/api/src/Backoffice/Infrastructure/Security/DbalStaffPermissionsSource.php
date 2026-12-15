<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * One indexed query per request of the panel: the roles of the staff member (by the primary key of
 * backoffice_staff_role) with their permissions, and the direct permissions (by the primary key of
 * backoffice_staff_access). Nothing is kept between requests.
 */
final readonly class DbalStaffPermissionsSource implements StaffPermissionsSource
{
    public function __construct(private Connection $connection)
    {
    }

    public function of(string $staffId): StaffPermissionSet
    {
        return $this->ofMany([$staffId])[$staffId];
    }

    public function ofMany(array $staffIds): array
    {
        $rows = [] === $staffIds ? [] : $this->connection->fetchAllAssociative(
            'SELECT sr.staff_id, r.id::text AS id, r.name, r.permissions::text AS permissions
               FROM backoffice_staff_role sr JOIN backoffice_role r ON r.id = sr.role_id
              WHERE sr.staff_id IN (:staff)
             UNION ALL
             SELECT a.staff_id, NULL, NULL, a.permissions::text FROM backoffice_staff_access a WHERE a.staff_id IN (:staff)',
            ['staff' => $staffIds],
            ['staff' => ArrayParameterType::STRING],
        );

        $roles = array_fill_keys($staffIds, []);
        $permissions = array_fill_keys($staffIds, []);
        foreach ($rows as $row) {
            \assert(\is_string($row['staff_id']));
            $staffId = $row['staff_id'];
            if (\is_string($row['id']) && \is_string($row['name'])) {
                $roles[$staffId][$row['id']] = $row['name'];
            }
            $decoded = json_decode(\is_string($row['permissions']) ? $row['permissions'] : '[]', true, 4, \JSON_THROW_ON_ERROR);
            foreach (\is_array($decoded) ? $decoded : [] as $permission) {
                if (\is_string($permission)) {
                    $permissions[$staffId][] = $permission;
                }
            }
        }

        $sets = [];
        foreach ($staffIds as $staffId) {
            $named = $roles[$staffId];
            uasort($named, static fn (string $a, string $b): int => [mb_strtolower($a), $a] <=> [mb_strtolower($b), $b]);
            $sets[$staffId] = new StaffPermissionSet($named, PermissionCatalog::ordered($permissions[$staffId]));
        }

        return $sets;
    }
}
