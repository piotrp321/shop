<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Staff\StaffAccount;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resources of access (docs/features/audit-log/spec.md, "Istniejące historie"): a role (its name, description
 * and permissions, the number of members when deleted), a staff member (one role gained or lost, all their roles and
 * direct permissions, their second factor and its exemption) and the login settings of the panel. The history of a
 * role and of a staff member is read from these entries.
 */
final class AccessAudit
{
    public const string LOGIN_SETTINGS_ID = 'backoffice';

    public static function role(): AuditResource
    {
        return new AuditResource(AccessChange::ROLE, ['name', 'description', 'permissions', 'memberCount']);
    }

    public static function staff(): AuditResource
    {
        return new AuditResource(AccessChange::STAFF, ['role', 'roles', 'permissions', 'totp', 'totpExempt']);
    }

    public static function loginSettings(): AuditResource
    {
        return new AuditResource('login_settings', ['totpRequired']);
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
