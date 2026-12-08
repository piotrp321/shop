<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Application\Port\Clock;
use App\Invoicing\Application\Port\CustomerAccounts;
use App\Invoicing\Domain\BillingProfileRepository;

/**
 * The remembered billing details end with the account (docs/features/invoicing/spec.md, F4): Keycloak tells the API
 * nothing when a customer deletes the account, so invoicing:forget-deleted-accounts (the CronJob order-expiry of the
 * chart) asks it about the customers with details, the one asked longest ago first, a batch per run, and removes the
 * details of the ones that are gone. The removal is the one of the account (BillingProfileRepository::forget): it keeps
 * the moment, so an OrderPlaced processed late does not bring the details back. The documents already issued are not
 * touched (D10).
 */
final readonly class BillingDetailsOfDeletedAccounts
{
    public function __construct(
        private BillingProfileRepository $profiles,
        private CustomerAccounts $accounts,
        private Clock $clock,
    ) {
    }

    /**
     * @return int the customers whose details were removed
     *
     * @throws \RuntimeException when Keycloak does not answer: the customers checked until then stay checked
     */
    public function forgetDeleted(int $batchSize): int
    {
        $removed = 0;
        foreach ($this->profiles->leastRecentlyChecked($batchSize) as $customerId) {
            $now = $this->clock->now();
            if ($this->accounts->exists($customerId)) {
                $this->profiles->markChecked($customerId, $now);

                continue;
            }
            $this->profiles->forget($customerId, $now);
            ++$removed;
        }

        return $removed;
    }
}
