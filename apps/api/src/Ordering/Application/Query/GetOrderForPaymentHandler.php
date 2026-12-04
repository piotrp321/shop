<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\OrderPaymentFactsReader;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The order for a payment, or null for every case without access: an unknown order, an id that is no UUID, a wrong
 * token, somebody else's order or an order of the other kind of owner. One answer, so the caller cannot tell them
 * apart. The order is read from its row alone (OrderPaymentFactsReader), not as the aggregate: the confirmation page
 * asks for it every few seconds.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetOrderForPaymentHandler
{
    public function __construct(
        private OrderPaymentFactsReader $orders,
        private Clock $clock,
    ) {
    }

    public function __invoke(GetOrderForPayment $query): ?OrderForPayment
    {
        try {
            $order = $this->orders->find(OrderId::fromString($query->orderId));
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (null === $order || !Order::accessGranted($order->owner, $order->accessToken, $query->access->claim())) {
            return null;
        }

        return new OrderForPayment(
            $order->orderId->toString(),
            $order->number,
            self::statusForPayment($order->status),
            $order->totalGross,
            $order->currency,
            $order->paymentDeadline,
            Order::payableAt($order->status, $order->paymentDeadline, $this->clock->now()),
        );
    }

    /**
     * The status of an order as Payment knows it (also for GetOrderPayability): an order shipped, delivered or returned
     * is `paid`, so Payment never learns the statuses of the panel.
     *
     * @return 'new'|'paid'|'cancelled'
     */
    public static function statusForPayment(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::New => 'new',
            OrderStatus::Paid, OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Returned => 'paid',
            OrderStatus::Cancelled => 'cancelled',
        };
    }
}
