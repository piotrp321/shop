<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetBackofficeOrder;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getOrder',
        summary: 'Order detail',
        description: 'The order with its contact, address, lines, totals, the moments of its statuses, the payment that paid it, '
            .'its history oldest first, its refund and its `version`, which the next change of the status or the completion of '
            .'the refund sends. `allowedTransitions` and `canCompleteRefund` say what the staff member of the token may do with it '
            .'now. Requires the `orders.view` permission.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The order.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeOrder')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(string $orderId): JsonResponse
    {
        $order = $this->handle(new GetBackofficeOrder($orderId));
        \assert($order instanceof BackofficeOrderView);

        return $this->responder->respond($order);
    }
}
