<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetOrderQueues;
use App\Ordering\Application\Query\GetOrderQueuesHandler;
use App\Ordering\Application\Query\OrderQueues;
use App\Shared\UI\Http\BoundedCountResponse;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getOrderQueues',
        summary: 'Order queues',
        description: 'The queues of work over the orders, each the `total` of the list it links to counted up to 1000 (`capped` above it) '
            .'and kept up to 5 minutes, so a number may be that late: the paid orders to ship (`status=paid`), the orders awaiting '
            .'payment (`status=new`), the pending and the overdue refunds (`refund=pending`, `refund=overdue`) and the return and '
            .'complaint requests waiting for a decision (the requests with `status=submitted`) with the complaints among them past the term '
            .'of the answer (14 days from the day after the submission, in Europe/Warsaw). A queue the roles of the staff member '
            .'do not show is null. Requires the `orders.view` permission.',
        tags: ['Ordering'],
        responses: [
            new OA\Response(response: 200, description: 'The queues.', content: new OA\JsonContent(ref: '#/components/schemas/OrderQueues')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
