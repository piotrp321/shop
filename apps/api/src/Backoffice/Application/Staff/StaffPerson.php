<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * A staff account in brief: who it is, without its TOTP.
 */
final readonly class StaffPerson
{
    public function __construct(
        public string $id,
        public string $username,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $email,
        public bool $enabled,
    ) {
    }
}
