<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Keycloak;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * GET /admin/realms/shop/users/{id} of the admin REST API: 200 is an account, 404 a deleted one, anything else (and a
 * Keycloak that does not answer) is no answer. It logs in as the service account of the client shop-accounts of the
 * realm shop (client credentials, secret KEYCLOAK_ACCOUNTS_CLIENT_SECRET; its only role is realm-management/view-users),
 * never as the administrator of the master realm; the session is opened on the first question. The one check of the modules that forget data with the account (Invoicing: billing
 * details, Customer: saved addresses), each through its own port.
 */
final class KeycloakShopAccounts
{
    private const string REALM = 'shop';
    private const string CLIENT = 'shop-accounts';

    private ?KeycloakAdminSession $admin = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(KEYCLOAK_INTERNAL_URL)%')]
        private readonly string $url,
        #[Autowire('%env(default::KEYCLOAK_ACCOUNTS_CLIENT_SECRET)%')]
        #[\SensitiveParameter]
        private readonly ?string $secret,
    ) {
    }

    public function exists(string $customerId): bool
    {
        if (null === $this->secret || '' === $this->secret) {
            throw new \RuntimeException('No secret of the Keycloak client shop-accounts: set KEYCLOAK_ACCOUNTS_CLIENT_SECRET.');
        }
        $this->admin ??= KeycloakAdminSession::serviceAccount($this->http, $this->url, self::REALM, self::CLIENT, $this->secret);

        try {
            $status = $this->admin->request('GET', '/'.self::REALM.'/users/'.rawurlencode($customerId))->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException(\sprintf('Keycloak does not answer about the account %s: %s', $customerId, $e->getMessage()), 0, $e);
        }

        return match ($status) {
            200 => true,
            404 => false,
            default => throw new \RuntimeException(\sprintf('Keycloak answered HTTP %d about the account %s.', $status, $customerId)),
        };
    }
}
