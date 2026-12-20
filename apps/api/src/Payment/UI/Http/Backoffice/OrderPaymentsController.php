<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Payment\Application\Query\ListOrderPayments;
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
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(string $orderId): JsonResponse
    {
        $payments = $this->queryBus->dispatch(new ListOrderPayments($orderId))->last(HandledStamp::class)?->getResult();
        \assert(\is_array($payments));

        /** @var list<\App\Payment\Application\Query\OrderPaymentView> $payments */
        return new JsonResponse(PaymentJson::orderPayments($payments));
    }
}
