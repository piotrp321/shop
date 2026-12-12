<?php

declare(strict_types=1);

namespace App\Customer\Application;

use App\Customer\Application\Port\Clock;
use App\Customer\Application\Port\CustomerAccounts;
use App\Customer\Domain\AddressBookRepository;
use App\Customer\Domain\WishlistRepository;

/**
 * The saved addresses end with the account (docs/features/checkout-delivery/spec.md, D1): Keycloak tells the API
 * nothing when a customer deletes the account, so customer:forget-deleted-accounts (the CronJob order-expiry of the
 * chart) asks it about the customers with addresses, the one asked longest ago first, a batch per run, and removes the
 * addresses of the ones that are gone. The favourite products (docs/features/wishlist/spec.md) end with the account the
 * same way, a batch of each.
 */
final readonly class AddressesOfDeletedAccounts
{
    public function __construct(
        private AddressBookRepository $books,
        private WishlistRepository $wishlists,
        private CustomerAccounts $accounts,
        private Clock $clock,
    ) {
    }

    /**
     * @return int the customers whose addresses were removed
     *
     * @throws \RuntimeException when Keycloak does not answer: the customers checked until then stay checked
     */
    public function forgetDeleted(int $batchSize): int
    {
        $removed = 0;
        foreach ($this->books->leastRecentlyChecked($batchSize) as $customerId) {
            if ($this->accounts->exists($customerId)) {
                $this->books->markChecked($customerId, $this->clock->now());

                continue;
            }
            $this->books->forget($customerId);
            $this->wishlists->forget($customerId);
            ++$removed;
        }
        foreach ($this->wishlists->leastRecentlyChecked($batchSize) as $customerId) {
            if ($this->accounts->exists($customerId)) {
                $this->wishlists->markChecked($customerId, $this->clock->now());

                continue;
            }
            $this->wishlists->forget($customerId);
            ++$removed;
        }

        return $removed;
    }
}
