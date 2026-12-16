<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Payment\Application\Query\ListOrderPayments;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The payments of an order for its details in the panel, for whoever sees orders. Payment does not ask Ordering whether
 * the order exists: an unknown order has no payments (an empty list). Every response is `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final readonly class OrderPaymentsController
{
    public function __construct(#[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus)
    {
    }

    #[Route('/api/v1/admin/orders/{orderId}/payments', name: 'payment_backoffice_order_payments', requirements: ['orderId' => PaymentRefundsController::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listOrderPayments',
        summary: 'Payments of an order',
        description: 'The payment attempts of an order, newest first (at most 100), each with the refund it needs and its completion. '
            .'An unknown order has none. Requires the `orders.view` permission.',
        tags: ['Payment'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The payments of the order. Possibly none.', content: new OA\JsonContent(ref: '#/components/schemas/OrderPayments')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` permission (problem details).'),
            new ProblemResponse(404, 'The id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(string $orderId): JsonResponse
    {
        $payments = $this->queryBus->dispatch(new ListOrderPayments($orderId))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($payments));

        /** @var list<\App\Payment\Application\Query\OrderPaymentView> $payments */
        return new JsonResponse(PaymentJson::orderPayments($payments));
    }
}
