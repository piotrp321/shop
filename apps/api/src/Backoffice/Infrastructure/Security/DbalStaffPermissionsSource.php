<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Security;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Backoffice\Application\Security\StaffPermissionSet;
use App\Backoffice\Application\Security\StaffPermissionsSource;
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
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id::text AS id, r.name, r.permissions::text AS permissions
               FROM backoffice_staff_role sr JOIN backoffice_role r ON r.id = sr.role_id
              WHERE sr.staff_id = :staff
             UNION ALL
             SELECT NULL, NULL, a.permissions::text FROM backoffice_staff_access a WHERE a.staff_id = :staff',
            ['staff' => $staffId],
        );

        $roles = [];
        $permissions = [];
        foreach ($rows as $row) {
            if (\is_string($row['id']) && \is_string($row['name'])) {
                $roles[$row['id']] = $row['name'];
            }
            $decoded = json_decode(\is_string($row['permissions']) ? $row['permissions'] : '[]', true, 4, \JSON_THROW_ON_ERROR);
            foreach (\is_array($decoded) ? $decoded : [] as $permission) {
                if (\is_string($permission)) {
                    $permissions[] = $permission;
                }
            }
        }
        uasort($roles, static fn (string $a, string $b): int => [mb_strtolower($a), $a] <=> [mb_strtolower($b), $b]);

        return new StaffPermissionSet($roles, PermissionCatalog::ordered($permissions));
    }
}
