<?php

declare(strict_types=1);

namespace App\Customer\Application\Port;

/**
 * The accounts of the customers (realm `shop` of Keycloak), as far as Customer needs to know whether one still exists.
 */
interface CustomerAccounts
{
    /**
     * @throws \RuntimeException when the answer is not known (Keycloak does not answer): the account is then kept
     */
    public function exists(string $customerId): bool;
}
