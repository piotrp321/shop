<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderStatus;

/**
 * An order as its customer sees it in the history: the lines and totals, the address, the moments of the statuses and
 * the pieces that came back by variant (null for an order not returned).
 * No history of changes, notes, data of staff, refund or payment. Amounts are in grosze.
 */
final readonly class CustomerOrderView
{
    /**
     * @param list<OrderLineView> $lines
     * @param ?array<string, int> $returnedQuantities the pieces returned by variant id, only of the lines that returned any
     */
    public function __construct(
        public string $orderId,
        public string $number,
        public string $status,
        public ShippingAddressView $shippingAddress,
        public array $lines,
        public ?OrderDiscountView $discount,
        public ?OrderDeliveryView $delivery,
        public ?OrderShipmentView $shipment,
        public OrderTotalsView $totals,
        public \DateTimeImmutable $placedAt,
        public \DateTimeImmutable $paymentDeadline,
        public bool $paymentDeadlinePassed,
        public ?\DateTimeImmutable $paidAt,
        public ?\DateTimeImmutable $shippedAt,
        public ?\DateTimeImmutable $deliveredAt,
        public ?\DateTimeImmutable $cancelledAt,
        public ?\DateTimeImmutable $returnedAt,
        public ?array $returnedQuantities,
    ) {
    }

    /**
     * @param \DateTimeImmutable $now the moment the payment deadline is checked against
     */
    public static function of(Order $order, \DateTimeImmutable $now): self
    {
        $base = OrderView::of($order);

        return new self(
            $base->orderId,
            $base->number,
            $base->status,
            $base->shippingAddress,
            $base->lines,
            $base->discount,
            $base->delivery,
            $base->shipment,
            $base->totals,
            $order->placedAt(),
            $order->paymentDeadline(),
            // The rule of Order::isPayable() for a new order: no payment can be started from the deadline on.
            OrderStatus::New === $order->status() && $now >= $order->paymentDeadline(),
            $order->paidAt(),
            $order->shippedAt(),
            $order->deliveredAt(),
            $order->cancelledAt(),
            $order->returnedAt(),
            $order->returnedQuantities(),
        );
    }
}
