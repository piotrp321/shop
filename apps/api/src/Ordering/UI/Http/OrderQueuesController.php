<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetOrderQueues;
use App\Ordering\Application\Query\GetOrderQueuesHandler;
use App\Ordering\Application\Query\OrderQueues;
use App\Shared\UI\Http\BoundedCountResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The tiles of the order list (ORDERS-ADMIN, Z6): each queue the staff member may see, counted as the list it links
 * to, up to GetOrderQueuesHandler::LIMIT and up to 5 minutes late; a queue the roles do not show is null and not
 * counted.
 */
final class OrderQueuesController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders/queues', name: 'ordering_backoffice_order_queues', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(): JsonResponse
    {
        $refunds = $this->authorization->isGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE);
        $queues = $this->handle(new GetOrderQueues(
            true,
            $this->authorization->isGranted(PermissionCatalog::ORDERS_PENDING_PAYMENTS_VIEW),
            $refunds,
            $refunds,
            $this->authorization->isGranted(PermissionCatalog::RETURNS_VIEW),
        ));
        \assert($queues instanceof OrderQueues);

        return new JsonResponse([
            'paidToShip' => BoundedCountResponse::ofNullable($queues->paidToShip),
            'awaitingPayment' => BoundedCountResponse::ofNullable($queues->awaitingPayment),
            'pendingRefunds' => BoundedCountResponse::ofNullable($queues->pendingRefunds),
            'overdueRefunds' => BoundedCountResponse::ofNullable($queues->overdueRefunds),
            'returnRequests' => BoundedCountResponse::ofNullable($queues->returnRequests),
            'overdueComplaints' => BoundedCountResponse::ofNullable($queues->overdueComplaints),
            'limit' => GetOrderQueuesHandler::LIMIT,
        ]);
    }
}
