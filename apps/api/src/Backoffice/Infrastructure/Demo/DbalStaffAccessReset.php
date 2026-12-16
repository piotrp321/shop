<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Demo;

use App\Backoffice\Application\Port\StaffAccessReset;
use Doctrine\DBAL\Connection;

/**
 * Empties the tables of the access of the staff in one statement (the demo seed only).
 */
final readonly class DbalStaffAccessReset implements StaffAccessReset
{
    public function __construct(private Connection $connection)
    {
    }

    public function reset(callable $seed): void
    {
        $this->connection->transactional(static function (Connection $connection) use ($seed): void {
            $connection->executeStatement('TRUNCATE backoffice_access_change, backoffice_staff_creation, backoffice_staff_role, backoffice_staff_access, backoffice_role');
            $seed();
        });
    }
}
