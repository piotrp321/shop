<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Staff\StaffAccount;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of access (docs/features/audit-log/spec.md, "Istniejące historie"): a role (its name, description
 * and permissions, the number of members when deleted) and the access of a staff member (one role gained or lost, or
 * all their roles and direct permissions). The history of a role and of a staff member is read from these entries.
 */
final class AccessAudit
{
    public static function role(): AuditResource
    {
        return new AuditResource(AccessChange::ROLE, ['name', 'description', 'permissions', 'memberCount']);
    }

    public static function staff(): AuditResource
    {
        return new AuditResource(AccessChange::STAFF, ['role', 'roles', 'permissions']);
    }

    /**
     * The name of a staff member shown with their entries: their full name, else their username.
     */
    public static function label(StaffAccount $account): string
    {
        $name = trim(($account->firstName ?? '').' '.($account->lastName ?? ''));

        return '' === $name ? $account->username : $name;
    }
}
