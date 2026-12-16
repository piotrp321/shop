<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestWindow;

/**
 * An order as its customer sees it in the history: the lines and totals, the address, the moments of the statuses and
 * the pieces that came back by variant (null for an order not returned), its return and complaint requests, the
 * window to submit one (null unless delivered) and the pieces still free to request by variant.
 * No history of changes, notes, data of staff, refund or payment. Amounts are in grosze.
 */
final readonly class CustomerOrderView
{
    /**
     * @param list<OrderLineView>     $lines
     * @param ?array<string, int>     $returnedQuantities    the pieces returned by variant id, only of the lines that returned any
     * @param list<ReturnRequestView> $returnRequests        by their sequence
     * @param array<string, int>      $requestableQuantities the pieces a request may still name by variant id (0 outside the window)
     */
    public function __construct(
        public string $orderId,
        public string $number,
        public string $status,
        public ?ShippingAddressView $shippingAddress,
        public ?OrderPickupPointView $pickupPoint,
        public array $lines,
        public ?OrderDiscountView $discount,
        public ?OrderCartPromotionView $cartPromotion,
        public ?OrderCartPromotionView $freeDelivery,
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
        public array $returnRequests,
        public ?ReturnRequestWindowView $returnRequestWindow,
        public array $requestableQuantities,
    ) {
    }

    /**
     * @param list<ReturnRequest> $requests every request of the order
     * @param \DateTimeImmutable  $now      the moment the payment deadline and the window are checked against
     */
    public static function of(Order $order, array $requests, \DateTimeImmutable $now): self
    {
        $base = OrderView::of($order);
        $window = ReturnRequestWindow::of($order);
        $requestable = [];
        foreach ($order->lines() as $line) {
            $requestable[$line->variantId()->toString()] = null === $window || [] === $window->kinds($now) ? 0 : ReturnRequest::freeQuantityOf($order, $requests, $line->variantId());
        }

        return new self(
            $base->orderId,
            $base->number,
            $base->status,
            $base->shippingAddress,
            $base->pickupPoint,
            $base->lines,
            $base->discount,
            $base->cartPromotion,
            $base->freeDelivery,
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
            array_map(static fn (ReturnRequest $request): ReturnRequestView => ReturnRequestView::of($request, $order->number()->toString()), $requests),
            null === $window ? null : ReturnRequestWindowView::of($window, $now),
            $requestable,
        );
    }
}
