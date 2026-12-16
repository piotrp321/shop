<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Profile;

use App\Backoffice\Application\Profile\StaffProfiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/** The profiles through DBAL: one upserted row per member, no aggregate (the last change wins). */
final readonly class DbalStaffProfiles implements StaffProfiles
{
    public function __construct(private Connection $connection)
    {
    }

    public function avatarKey(string $staffId): ?string
    {
        $key = $this->connection->fetchOne('SELECT avatar_key FROM backoffice_staff_profile WHERE staff_id = ?', [$staffId]);

        return \is_string($key) ? $key : null;
    }

    public function avatarKeys(array $staffIds): array
    {
        if ([] === $staffIds) {
            return [];
        }
        $keys = [];
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT staff_id, avatar_key FROM backoffice_staff_profile WHERE staff_id IN (?) AND avatar_key IS NOT NULL',
            [$staffIds],
            [ArrayParameterType::STRING],
        );
        foreach ($rows as $id => $key) {
            \is_string($key) && $keys[(string) $id] = $key;
        }

        return $keys;
    }

    public function setAvatar(string $staffId, ?string $avatarKey, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'INSERT INTO backoffice_staff_profile (staff_id, avatar_key, updated_at) VALUES (:staff, :key, :now) ON CONFLICT (staff_id) DO UPDATE SET avatar_key = EXCLUDED.avatar_key, updated_at = EXCLUDED.updated_at',
            ['staff' => $staffId, 'key' => $avatarKey, 'now' => $now],
            ['now' => Types::DATETIMETZ_IMMUTABLE],
        );
    }
}
