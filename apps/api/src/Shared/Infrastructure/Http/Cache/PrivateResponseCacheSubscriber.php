<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every response under /api/v1 that is not explicitly `public` (the public reads of the catalog set it) is
 * `private, no-store`: the cart, orders, payments, the panel and the account, their problems, the 401, 403 and 503 of
 * the firewall and the 404 of a path that matches no route alike. A new endpoint is private without remembering it.
 */
final class PrivateResponseCacheSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Late, after anything else that may have set caching headers.
        return [KernelEvents::RESPONSE => ['onResponse', -200]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        if (!$event->isMainRequest() || ('/api/v1' !== $path && !str_starts_with($path, '/api/v1/'))) {
            return;
        }

        $headers = $event->getResponse()->headers;
        if ($headers->hasCacheControlDirective('public')) {
            return;
        }
        $headers->remove('Cache-Control');
        $headers->set('Cache-Control', 'private, no-store');
    }
}
