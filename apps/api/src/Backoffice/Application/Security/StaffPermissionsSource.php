<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Security;

/**
 * Reads the roles and the direct permissions of a staff member in one query, once per request of the panel.
 */
interface StaffPermissionsSource
{
    public function of(string $staffId): StaffPermissionSet;
}
