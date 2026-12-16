<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure\Keycloak;

use App\Customer\Application\Port\CustomerAccounts;
use App\Shared\Infrastructure\Keycloak\KeycloakShopAccounts;

/**
 * Whether the account of a customer still exists, asked of Keycloak (KeycloakShopAccounts).
 */
final readonly class KeycloakCustomerAccounts implements CustomerAccounts
{
    public function __construct(private KeycloakShopAccounts $accounts)
    {
    }

    public function exists(string $customerId): bool
    {
        return $this->accounts->exists($customerId);
    }
}
