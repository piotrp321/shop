<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit as Limit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Counts one request against a limiter of config/packages/rate_limiter.yaml and answers the one over the limit (spec:
 * docs/features/hardening/spec.md, D4–D8): a 429 problem with a Polish `detail`, `Retry-After` in seconds and
 * `private, no-store`. Every limiter locks its key (RateLimitLockFactory; spec: docs/features/abuse-limits/spec.md,
 * D1): a key held by another request for the whole wait is refused the same way (`Retry-After: 1`), and a failure of
 * Redis at the connection (RateLimitRedis) or at the lock lets the request through without a limit (fail open, D7 of
 * HARDENING).
 *
 * RateLimitSubscriber calls it for the limiter a route names, before the controller. A controller calls it itself only
 * for a limit that depends on the body of the request (OrderPlacement: an order with a discount code).
 *
 * The key (a key constant of RateLimit): `guest:<address>`, `customer:<sub>`, `<provider>:<address>` or `path:<path>`,
 * with the address of ClientIp; the prefixes keep the spaces of guests and customers apart. A customer key without a
 * user (the firewall refuses it first) counts by the guest address.
 */
final readonly class RateLimitGate
{
    public const string DETAIL = 'Zbyt wiele prób. Spróbuj ponownie za kilka minut.';

    /** `Retry-After` of a request refused because another request held the lock of its key. */
    private const int CONTENDED_RETRY_AFTER = 1;

    public function __construct(
        #[AutowireLocator('rate_limiter', indexAttribute: 'name')]
        private ContainerInterface $limiters,
        private ClientIp $clientIp,
        private TokenStorageInterface $tokens,
    ) {
    }

    /**
     * @param string                                   $limiter a limiter constant of RateLimit
     * @param string|null                              $key     a key constant of RateLimit; by the guest address when null
     * @param array{type: string, detail: string}|null $problem the `type` and the `detail` of the 429 of an endpoint that
     *                                                          has to tell this limit from another one of its own
     *
     * @return JsonResponse|null the 429 of a request over the limit, null for one that passes
     */
    public function refusal(Request $request, string $limiter, ?string $key, ?array $problem = null): ?JsonResponse
    {
        try {
            // The limiter and its connection to Redis come into being here, on a request with a limit only.
            $factory = $this->limiters->get($limiter);
            \assert($factory instanceof RateLimiterFactoryInterface);
            $limit = $factory->create($this->key($request, $key))->consume();
        } catch (RateLimitLockContended) {
            // Another request held the key for the whole wait: refused like a request over the limit.
            return self::tooManyRequests(self::CONTENDED_RETRY_AFTER, $problem);
        } catch (RateLimitLockUnavailable) {
            // Redis failed at the connection or the lock (RateLimitRedis or the lock logged it): no counter was called and the
            // request passes without a limit.
            return null;
        }

        return $limit->isAccepted() ? null : self::tooManyRequests(self::secondsUntil($limit), $problem);
    }

    private function key(Request $request, ?string $kind): string
    {
        if (RateLimit::BY_CUSTOMER === $kind) {
            $customer = (string) $this->tokens->getToken()?->getUserIdentifier();
            if ('' !== $customer) {
                return 'customer:'.$customer;
            }
        }
        if (RateLimit::BY_PROVIDER === $kind) {
            return $request->attributes->getString('provider').':'.$this->clientIp->of($request);
        }
        if (RateLimit::BY_PATH === $kind) {
            return 'path:'.strtolower($request->getPathInfo());
        }

        return 'guest:'.$this->clientIp->of($request);
    }

    private static function secondsUntil(Limit $limit): int
    {
        return max(1, (int) ceil((float) $limit->getRetryAfter()->format('U.u') - microtime(true)));
    }

    /**
     * @param array{type: string, detail: string}|null $problem
     */
    private static function tooManyRequests(int $seconds, ?array $problem): JsonResponse
    {
        $status = Response::HTTP_TOO_MANY_REQUESTS;
        $response = new JsonResponse(
            ['type' => $problem['type'] ?? 'about:blank', 'title' => Response::$statusTexts[$status], 'status' => $status, 'detail' => $problem['detail'] ?? self::DETAIL],
            $status,
            ['Retry-After' => (string) $seconds, 'Cache-Control' => 'private, no-store'],
        );
        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }
}
