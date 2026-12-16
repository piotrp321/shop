<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Query;

use App\Backoffice\Application\Access\AccessActor;
use App\Backoffice\Application\Staff\StaffListFilter;

/**
 * A page of the staff accounts (docs/features/staff-admin/spec.md, "Lista"): the search matches the username, the
 * names and the e-mail address; the filters narrow by a role, the status and the state of TOTP.
 */
final readonly class ListStaffAccounts
{
    public function __construct(
        public StaffListFilter $filter,
        public int $page,
        public int $perPage,
        public AccessActor $actor,
    ) {
    }
}
