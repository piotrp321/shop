<?php

declare(strict_types=1);

namespace App\Customer\Domain;

interface WishlistRepository
{
    /**
     * The list of the customer under a lock of the customer held to the end of the transaction (an empty list when
     * the customer has no favourites).
     */
    public function lock(string $customerId): Wishlist;

    /** The list as it is, without a lock (a read). */
    public function get(string $customerId): Wishlist;

    /**
     * Writes the list as it is: removed products are deleted, new ones inserted at $now.
     */
    public function save(Wishlist $wishlist, \DateTimeImmutable $now): void;

    /**
     * The customers with favourites, the one checked in Keycloak longest ago first (AddressesOfDeletedAccounts).
     *
     * @return list<string>
     */
    public function leastRecentlyChecked(int $limit): array;

    public function markChecked(string $customerId, \DateTimeImmutable $at): void;

    /** Removes every favourite of the customer. */
    public function forget(string $customerId): void;
}
