<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

/**
 * The attribute of the staff accounts and of the login settings; StaffSecurityVoter decides it (administrators only).
 */
final class StaffSecurityAttributes
{
    public const string MANAGE_STAFF_SECURITY = 'MANAGE_STAFF_SECURITY';
}
