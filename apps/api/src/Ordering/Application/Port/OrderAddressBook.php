<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The address book of the customer (Customer): the placement saves the shipping address there when the customer
 * asks (docs/features/checkout-delivery/spec.md, D3), in its transaction. An address already in the book or a full
 * book is skipped without an error.
 */
interface OrderAddressBook
{
    public function save(string $customerId, string $fullName, string $phone, string $street, string $postalCode, string $city): void;
}
