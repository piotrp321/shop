<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * The access of a staff member with the sources of each effective permission.
 */
final readonly class GetStaffAccess
{
    public function __construct(
        public string $staffId,
        public AccessActor $actor,
    ) {
    }
}
