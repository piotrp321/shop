<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Applies the rate limit that a route names in its RateLimit::ROUTE_DEFAULT (spec: docs/features/hardening/spec.md,
 * D4–D8): after the firewall, before the controller, so a refused request reads no body, checks no signature and
 * dispatches no command. Every request of the route uses the limit, also a repeated Idempotency-Key and one that the
 * validation refuses. RateLimitGate counts the request by the key of RateLimit::KEY_ROUTE_DEFAULT and gives the 429.
 *
 * With RateLimit::QUERY_ROUTE_DEFAULT, only a request whose query has that parameter with a non-empty value counts.
 */
final readonly class RateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(private RateLimitGate $gate)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Right after the firewall (8), which authenticates the customer of the token.
        return [KernelEvents::REQUEST => ['onRequest', 4]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $name = $request->attributes->get(RateLimit::ROUTE_DEFAULT);
        if (!$event->isMainRequest() || !\is_string($name)) {
            return;
        }
        $parameter = $request->attributes->get(RateLimit::QUERY_ROUTE_DEFAULT);
        if (\is_string($parameter) && '' === ($request->query->all()[$parameter] ?? '')) {
            return;
        }
        $key = $request->attributes->get(RateLimit::KEY_ROUTE_DEFAULT);
        $refusal = $this->gate->refusal($request, $name, \is_string($key) ? $key : null);
        if (null !== $refusal) {
            $event->setResponse($refusal);
        }
    }
}
