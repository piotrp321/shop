<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\OrderAddressBook;

final class InMemoryOrderAddressBook implements OrderAddressBook
{
    /** @var list<list<string>> the customer id and the fields of each saved address */
    public array $saved = [];

    public function save(string $customerId, string $fullName, string $phone, string $street, string $postalCode, string $city): void
    {
        $this->saved[] = [$customerId, $fullName, $phone, $street, $postalCode, $city];
    }
}
