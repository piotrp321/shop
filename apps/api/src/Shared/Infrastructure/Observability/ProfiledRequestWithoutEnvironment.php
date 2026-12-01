<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The Symfony Profiler of the diagnostic API (environment `profiler`, infra/k8s/charts/shop/templates/api-profiler.yaml) keeps the
 * server parameters of a profiled request (Request > Server Parameters), and FrankenPHP puts the whole environment of the process
 * there: every secret of the shop. Before the profiler collects (its listener runs at -100) the variables of the process and of
 * Dotenv are taken out of the request, so a profile holds what the request brought (its headers, the bearer token included) and
 * no secret of the pod. Only in `profiler`: the local `dev` has no secrets of the server.
 */
#[When(env: 'profiler')]
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -90)]
final readonly class ProfiledRequestWithoutEnvironment
{
    public function __invoke(ResponseEvent $event): void
    {
        $server = $event->getRequest()->server;
        foreach (array_keys(getenv() + $_ENV) as $name) {
            $server->remove((string) $name);
        }
    }
}
