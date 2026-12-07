<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Staff;

use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Shared\Infrastructure\Keycloak\KeycloakAdminSession;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The admin REST API of one realm for the staff module, on the session of the service account backoffice-api. A request
 * is sent at once and read later, so requests sent one after another run in parallel; requests sent together are read
 * together (readAll), because a response left unread throws when it is destroyed. Anything but an answer of 2xx
 * (an unreachable Keycloak, a refused token, another status, a body that is no JSON) is StaffDirectoryUnavailable with
 * the request and the status, never a credential; a 404 is what the caller makes of it. A refused token (401) is renewed
 * once (KeycloakAdminSession::renewed): the end of all sessions of the realm refuses the token every process holds.
 */
final readonly class KeycloakRealmApi
{
    public function __construct(
        private KeycloakAdminSession $session,
        private string $realm,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws StaffDirectoryUnavailable when no token can be taken
     */
    public function send(string $method, string $path, array $options = []): ResponseInterface
    {
        try {
            return $this->session->request($method, '/'.rawurlencode($this->realm).$path, $options);
        } catch (\RuntimeException $e) {
            throw new StaffDirectoryUnavailable($e->getMessage(), 0, $e);
        }
    }

    /**
     * The JSON of the answer, null for an empty body.
     *
     * @param \Closure(): mixed|null $onNotFound what a 404 means; without it a 404 is a failure
     *
     * @throws StaffDirectoryUnavailable
     */
    public function read(ResponseInterface $response, ?\Closure $onNotFound = null): mixed
    {
        $method = $response->getInfo('http_method');
        $url = $response->getInfo('url');
        $request = (\is_string($method) ? $method : '?').' '.(\is_string($url) ? (string) parse_url($url, \PHP_URL_PATH) : '?');
        try {
            $status = $response->getStatusCode();
            if (401 === $status && null !== $renewed = $this->renewed($response)) {
                return $this->read($renewed, $onNotFound);
            }
            if (404 === $status && null !== $onNotFound) {
                return $onNotFound();
            }
            if ($status < 200 || $status >= 300) {
                throw new StaffDirectoryUnavailable(\sprintf('Keycloak answered %d to %s.', $status, $request));
            }
            $body = $response->getContent();

            return '' === $body ? null : json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException $e) {
            throw new StaffDirectoryUnavailable(\sprintf('Keycloak gave no answer to %s: %s', $request, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Every response read, also after one fails; then the first failure is thrown.
     *
     * @template K of array-key
     *
     * @param array<K, ResponseInterface> $responses
     * @param \Closure(): mixed|null      $onNotFound
     *
     * @return array<K, mixed>
     *
     * @throws StaffDirectoryUnavailable
     */
    public function readAll(array $responses, ?\Closure $onNotFound = null): array
    {
        $bodies = [];
        $failure = null;
        foreach ($responses as $key => $response) {
            try {
                $bodies[$key] = $this->read($response, $onNotFound);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        return null === $failure ? $bodies : throw $failure;
    }

    /**
     * @throws StaffDirectoryUnavailable when no token can be taken
     */
    private function renewed(ResponseInterface $response): ?ResponseInterface
    {
        try {
            return $this->session->renewed($response);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new StaffDirectoryUnavailable($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed>   $options
     * @param \Closure(): mixed|null $onNotFound
     *
     * @throws StaffDirectoryUnavailable
     */
    public function call(string $method, string $path, array $options = [], ?\Closure $onNotFound = null): mixed
    {
        return $this->read($this->send($method, $path, $options), $onNotFound);
    }
}
