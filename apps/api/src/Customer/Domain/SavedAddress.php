<?php

declare(strict_types=1);

namespace App\Customer\Domain;

/**
 * One address of the address book with its id (UUID in lower case) and the moment it was saved.
 */
final readonly class SavedAddress
{
    public function __construct(
        public string $id,
        public Address $address,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
