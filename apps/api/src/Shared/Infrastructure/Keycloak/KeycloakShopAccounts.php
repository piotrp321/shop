<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Keycloak;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * GET /admin/realms/shop/users/{id} of the admin REST API: 200 is an account, 404 a deleted one, anything else (and a
 * Keycloak that does not answer) is no answer. It logs in as the administrator of the master realm with
 * KC_BOOTSTRAP_ADMIN_PASSWORD (the secret of the stack that the steps of the demo data accounts use too); the session is
 * opened on the first question. The one check of the modules that forget data with the account (Invoicing: billing
 * details, Customer: saved addresses), each through its own port.
 */
final class KeycloakShopAccounts
{
    private const string REALM = 'shop';

    private ?KeycloakAdminSession $admin = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(KEYCLOAK_INTERNAL_URL)%')]
        private readonly string $url,
        #[Autowire('%env(default::KC_BOOTSTRAP_ADMIN_PASSWORD)%')]
        #[\SensitiveParameter]
        private readonly ?string $password,
    ) {
    }

    public function exists(string $customerId): bool
    {
        if (null === $this->password || '' === $this->password) {
            throw new \RuntimeException('No password of the Keycloak administrator: set KC_BOOTSTRAP_ADMIN_PASSWORD.');
        }
        $this->admin ??= KeycloakAdminSession::administrator($this->http, $this->url, 'admin', $this->password);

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
