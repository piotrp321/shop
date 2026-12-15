<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * A role with what the actor may do with it.
 */
final readonly class RoleView
{
    public function __construct(
        public Role $role,
        public bool $canManage,
    ) {
    }
}
