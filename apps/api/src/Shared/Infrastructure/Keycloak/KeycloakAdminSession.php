<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Keycloak;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A session of the admin REST API of Keycloak, the one in the project (docs/features/admin-totp/spec.md, T15). Its
 * token comes from one of two sources: the administrator of the realm master over the client admin-cli and a password
 * (the steps of the demo data accounts), or the service account of a confidential client of a realm (the staff accounts
 * of the panel, client backoffice-api). The token is taken anew shortly before it expires (the token of master lives a
 * minute, an import of a million accounts many). The password or the secret never leaves this class, and no message
 * carries it. A request Keycloak refuses with 401 is sent once more with a new token (renewed): logout-all of a realm moves its
 * notBefore, which refuses every token issued before, also the one this session holds and the one of every other process.
 */
final class KeycloakAdminSession
{
    /** A token this close to its expiry is not used for a new request. */
    private const int EXPIRY_MARGIN_SECONDS = 15;
    private const float TOKEN_TIMEOUT_SECONDS = 30.0;

    private ?string $token = null;
    private float $expiresAt = 0.0;
    /** @var \WeakMap<ResponseInterface, array{string, string, array<string, mixed>, string}> the request of a response and its token */
    private \WeakMap $sent;

    /**
     * @param array<string, string> $grant the form of the token request
     */
    private function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $url,
        private readonly string $realm,
        private readonly string $identity,
        #[\SensitiveParameter]
        private readonly array $grant,
    ) {
        $this->sent = new \WeakMap();
    }

    /**
     * The administrator of the realm master (client admin-cli, password grant).
     */
    public static function administrator(HttpClientInterface $http, string $url, string $user, #[\SensitiveParameter] string $password): self
    {
        return new self($http, $url, 'master', 'the administrator '.$user, [
            'grant_type' => 'password', 'client_id' => 'admin-cli', 'username' => $user, 'password' => $password,
        ]);
    }

    /**
     * The service account of the confidential client of the realm (client credentials grant).
     */
    public static function serviceAccount(HttpClientInterface $http, string $url, string $realm, string $clientId, #[\SensitiveParameter] string $secret): self
    {
        return new self($http, $url, $realm, 'the service account of '.$clientId, [
            'grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $secret,
        ]);
    }

    /**
     * A request to the admin REST API, under /admin/realms; the path is relative to it. The response is lazy, as every
     * response of the HTTP client: a failure of the transport surfaces when it is read.
     *
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException when no token can be taken
     */
    public function request(string $method, string $path, array $options = []): ResponseInterface
    {
        $token = $this->token();
        $response = $this->send($method, $path, $options, $token);
        $this->sent[$response] = [$method, $path, $options, $token];

        return $response;
    }

    /**
     * The request of the response sent again, once, when Keycloak refused its token (401): with a new token if the
     * refused one is still the token of the session, else with the one another response already renewed. Null for any
     * other status and for a response this method gave.
     *
     * @throws \RuntimeException when no token can be taken
     */
    public function renewed(ResponseInterface $response): ?ResponseInterface
    {
        $sent = $this->sent[$response] ?? null;
        if (null === $sent || 401 !== $response->getStatusCode()) {
            return null;
        }
        unset($this->sent[$response]);
        [$method, $path, $options, $token] = $sent;
        if ($token === $this->token) {
            $this->token = null;
        }

        return $this->send($method, $path, $options, $this->token());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function send(string $method, string $path, array $options, string $token): ResponseInterface
    {
        $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];

        return $this->http->request($method, rtrim($this->url, '/').'/admin/realms'.$path, [
            ...$options,
            'headers' => [...$headers, 'Authorization' => 'Bearer '.$token],
        ]);
    }

    private function token(): string
    {
        if (null !== $this->token && microtime(true) < $this->expiresAt - self::EXPIRY_MARGIN_SECONDS) {
            return $this->token;
        }
        try {
            $response = $this->http->request('POST', rtrim($this->url, '/').'/realms/'.$this->realm.'/protocol/openid-connect/token', [
                'body' => $this->grant,
                'timeout' => self::TOKEN_TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            $body = 200 === $status ? $response->toArray(false) : [];
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException(\sprintf('Keycloak at %s does not answer: %s', $this->url, $e->getMessage()), 0, $e);
        }
        $token = $body['access_token'] ?? null;
        $lifetime = $body['expires_in'] ?? null;
        if (!\is_string($token) || !\is_int($lifetime)) {
            throw new \RuntimeException(\sprintf('Keycloak at %s refused the token of %s (HTTP %d).', $this->url, $this->identity, $status));
        }
        $this->token = $token;
        $this->expiresAt = microtime(true) + $lifetime;

        return $token;
    }
}
