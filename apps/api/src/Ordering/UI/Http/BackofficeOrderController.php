<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetBackofficeOrder;
use App\Ordering\Application\View\BackofficeOrderView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An order in the panel. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeOrderController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown order. */
    public const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly BackofficeOrderResponder $responder,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}', name: 'ordering_backoffice_order', requirements: ['orderId' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(string $orderId): JsonResponse
    {
        $order = $this->handle(new GetBackofficeOrder($orderId));
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}
