<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderReturn;
use App\Ordering\Domain\OrderStatusChange;
use App\Ordering\Domain\Refund;
use App\Ordering\Domain\StaffTransition;

/**
 * An order as the panel shows it: the customer (null for a guest), the contact, the address, the billing details, the lines and totals, the moments of the statuses, the
 * payment, the version the next change of staff refers to, the history (oldest first), the refund of a cancellation,
 * the returns (oldest first, each with its refund and restock) and the transitions the status allows
 * (statusTransitions, OrderStatus::allowedStaffTransitions(); which of them the staff member may make is for the
 * voter), whether the status allows the tracking number to be changed, and the pieces that came back by variant with
 * all returns (returnedQuantities, null for an order without a return), the payment state (a value of PaymentState) and
 * what each transition does besides the status (transitionEffects), whether staff may correct the details now
 * (detailsChangeable; whether the staff member may is for the voter) and the history of the details (oldest first).
 * Amounts are in grosze.
 */
final readonly class BackofficeOrderView
{
    /**
     * @param list<OrderLineView>          $lines
     * @param list<StatusChangeView>       $history
     * @param list<string>                 $statusTransitions  values of StaffTransition
     * @param list<TransitionEffectsView>  $transitionEffects  what each of the status transitions does besides the status, in their order
     * @param list<OrderReturnView>        $returns            oldest first
     * @param ?array<string, int>          $returnedQuantities the pieces returned by variant id, only of the lines that returned any
     * @param list<OrderDetailsChangeView> $detailsHistory     oldest first
     */
    public function __construct(
        public string $orderId,
        public string $number,
        public string $status,
        public int $version,
        public string $email,
        public string $fullName,
        public string $phone,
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
        public ?\DateTimeImmutable $paidAt,
        public ?string $paymentId,
        public ?\DateTimeImmutable $shippedAt,
        public ?\DateTimeImmutable $deliveredAt,
        public ?\DateTimeImmutable $cancelledAt,
        public ?string $cancellationReason,
        public ?\DateTimeImmutable $returnedAt,
        public array $history,
        public ?RefundView $refund,
        public array $statusTransitions,
        public ?string $customerId,
        public bool $trackingNumberChangeable,
        public array $returns,
        public ?BillingDetailsView $billingDetails,
        public ?array $returnedQuantities,
        public string $paymentState,
        public array $transitionEffects,
        public bool $detailsChangeable,
        public array $detailsHistory,
        public bool $emailChangeable,
    ) {
    }

    /**
     * @param \DateTimeImmutable $now the moment the refund is overdue against
     */
    public static function of(Order $order, \DateTimeImmutable $now): self
    {
        $base = OrderView::of($order);
        $refund = $order->refund();

        return new self(
            $base->orderId,
            $base->number,
            $base->status,
            $order->version(),
            $base->email,
            $base->fullName,
            $base->phone,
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
            $order->paidAt(),
            $order->paymentId()?->toString(),
            $order->shippedAt(),
            $order->deliveredAt(),
            $order->cancelledAt(),
            $order->cancellationReason()?->value,
            $order->returnedAt(),
            array_map(
                static fn (OrderStatusChange $change): StatusChangeView => new StatusChangeView(
                    $change->from()?->value,
                    $change->to()->value,
                    $change->occurredAt(),
                    $change->actor()->type()->value,
                    $change->actor()->staffMember()?->staffId(),
                    $change->actor()->staffMember()?->username(),
                    $change->note(),
                ),
                $order->history(),
            ),
            null === $refund ? null : self::refund($refund, $now),
            array_map(static fn (StaffTransition $transition): string => $transition->value, $order->status()->allowedStaffTransitions()),
            $order->owner()->customerId(),
            $order->status()->allowsTrackingNumberChange(),
            array_map(static fn (OrderReturn $return): OrderReturnView => self::orderReturn($return, $now), $order->returns()),
            BillingDetailsView::of($order->billingDetails()),
            $order->returnedQuantities(),
            $order->paymentState()->value,
            array_map(static fn (StaffTransition $transition): TransitionEffectsView => TransitionEffectsView::of($order, $transition, $now), $order->status()->allowedStaffTransitions()),
            $order->detailsChangeable(),
            array_map(OrderDetailsChangeView::of(...), $order->detailsHistory()),
            $order->emailChangeable(),
        );
    }

    /**
     * Whether a refund waits to be made: of the cancellation or of a return.
     */
    public function hasPendingRefund(): bool
    {
        if (null !== $this->refund && null === $this->refund->completedAt) {
            return true;
        }
        foreach ($this->returns as $return) {
            if (null === $return->refund->completedAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the goods of a return wait to be put back on the stock.
     */
    public function hasPendingRestock(): bool
    {
        foreach ($this->returns as $return) {
            if (null === $return->restock) {
                return true;
            }
        }

        return false;
    }

    private static function refund(Refund $refund, \DateTimeImmutable $now): RefundView
    {
        return new RefundView(
            $refund->amount()->amount(),
            $refund->amount()->currency()->value,
            $refund->dueAt(),
            $refund->isOverdue($now),
            $refund->completedAt(),
            $refund->completedBy()?->staffId(),
            $refund->completedBy()?->username(),
            $refund->note(),
        );
    }

    private static function orderReturn(OrderReturn $return, \DateTimeImmutable $now): OrderReturnView
    {
        $restock = $return->restock();

        return new OrderReturnView(
            $return->id()->toString(),
            $return->sequence(),
            $return->registeredAt(),
            $return->staff()->staffId(),
            $return->staff()->username(),
            $return->note(),
            $return->quantities(),
            self::refund($return->refund(), $now),
            null === $restock ? null : new ReturnRestockView(
                $return->id()->toString(),
                $return->sequence(),
                $restock->restockedAt(),
                $restock->staff()->staffId(),
                $restock->staff()->username(),
                $restock->note(),
                $restock->quantities(),
            ),
            $return->requestId(),
        );
    }
}
