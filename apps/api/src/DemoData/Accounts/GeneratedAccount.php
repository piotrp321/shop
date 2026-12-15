<?php

declare(strict_types=1);

namespace App\DemoData\Accounts;

/**
 * An account of the generator: a customer of the realm shop (the e-mail address is the username) or a staff
 * member of the realm backoffice (`<f>.<last>`, no e-mail address). No account has a realm role or credentials; a customer
 * is disabled, a staff member is enabled or not as the plan says.
 */
final readonly class GeneratedAccount
{
    public function __construct(
        public string $id,
        public int $number,
        public string $username,
        public ?string $email,
        public string $firstName,
        public string $lastName,
        public bool $enabled,
        public Person $person,
    ) {
    }
}
