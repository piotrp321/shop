<?php

declare(strict_types=1);

namespace App\Tests\Support\Contract;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Validates every answer of the test client against the OpenAPI documents (ApiContract). Registered only in the test
 * kernels (tests/Support), so production has no cost. On `kernel.terminate`, which the test client calls after the
 * answer, so a violation fails the test instead of becoming an error answer.
 */
final class ContractValidationSubscriber implements EventSubscriberInterface
{
    /** @var array<string, string>|null the path of each route, by name */
    private static ?array $paths = null;

    public function __construct(private readonly RouterInterface $router)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        // No route: the path or the method has none (404, 405 of the router), so there is no operation to check.
        if (!\is_string($route)) {
            return;
        }
        // The paths of the routes are read once per process: the collection is loaded from the controllers anew by
        // every kernel, and the test client boots a kernel per request.
        self::$paths ??= array_map(static fn (Route $route): string => $route->getPath(), $this->router->getRouteCollection()->all());
        $template = self::$paths[$route] ?? null;
        if (null === $template) {
            return;
        }
        ApiContract::check($template, $request, $event->getResponse());
    }
}
