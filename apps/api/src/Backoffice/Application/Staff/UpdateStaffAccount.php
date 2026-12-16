<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Backoffice\Application\Access\AccessActor;

/**
 * Sets the names and the e-mail address of a staff account; its username never changes.
 */
final readonly class UpdateStaffAccount
{
    public function __construct(
        public AccessActor $actor,
        public string $staffId,
        public string $firstName,
        public string $lastName,
        public ?string $email,
    ) {
    }
}
