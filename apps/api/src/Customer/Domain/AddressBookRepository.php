<?php

declare(strict_types=1);

namespace App\Customer\Domain;

interface AddressBookRepository
{
    /**
     * The book of the customer under a lock of the customer held to the end of the transaction (an empty book when
     * the customer has no addresses).
     */
    public function lock(string $customerId): AddressBook;

    /** The book as it is, without a lock (a read). */
    public function get(string $customerId): AddressBook;

    /**
     * Writes the book as it is: removed addresses are deleted, the others inserted or updated.
     */
    public function save(AddressBook $book): void;

    /**
     * The customers with addresses, the one checked in Keycloak longest ago first (AddressesOfDeletedAccounts).
     *
     * @return list<string>
     */
    public function leastRecentlyChecked(int $limit): array;

    public function markChecked(string $customerId, \DateTimeImmutable $at): void;

    /** Removes every address of the customer. */
    public function forget(string $customerId): void;
}
