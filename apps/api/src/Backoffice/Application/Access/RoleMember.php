<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Staff\StaffPerson;

/**
 * A member of a role with what the actor may do with them.
 */
final readonly class RoleMember
{
    public function __construct(
        public StaffPerson $person,
        public bool $canManage,
    ) {
    }
}
