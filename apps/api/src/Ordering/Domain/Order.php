<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Event\DomainEvent;

/**
 * An order placed from a cart: copies of the lines (names, labels, unit prices), the contact and the shipping
 * address as they were at the moment of placement, never references. The totals are computed from the lines (after
 * the discount) and the delivery. An order placed with a discount code keeps a copy of it (OrderDiscount); the discounts
 * of its lines add up to the amount of that copy, and to 0 without a code. Every new order has a delivery (the copy of
 * the method and its cost split over the VAT rates of the lines, OrderDelivery); an order stored before the delivery
 * has none and costs only its lines (docs/features/delivery/spec.md, P17, P19).
 *
 * The Idempotency-Key and the fingerprint of the request tell a repeated placement (isReplayOf()) from another one.
 * The version is the stored version the state is based on (optimistic locking): paying and cancelling an order
 * concurrently ends with one of them, the other is refused when it saves.
 *
 * A new order is to be paid by its deadline, PAYMENT_TIME after the placement. Whether a payment pays it is decided
 * by the moment the provider executed it, not by when the news arrives: the webhooks get DELIVERY_WINDOW after the
 * deadline, and only then is an order still unpaid cancelled. A cancelled order is never paid. A guest reaches the
 * order by its access token, a customer by the id.
 *
 * Staff take an order on (cancel, ship, deliver, registerReturn) only as the table of OrderStatus allows. A
 * cancellation of a paid order by staff creates the refund of the gross total with the delivery (P13). An order has
 * any number of returns (OrderReturn, D2 of docs/features/post-sale/spec.md): each keeps its returned pieces and
 * creates the refund of their value, the delivery only with the return after which everything came back
 * (returnRefund(), D7 of docs/features/invoicing/spec.md); the pieces of all returns add up to at most the ordered
 * ones. A refund is due REFUND_TIME later, and staff then mark it completed. Every change of the status appends an
 * entry to the history, which is never rewritten. Before the shipment staff may correct the contact, the address or the
 * pickup point and the billing details (changeDetails()), each correction an entry of the history of the details.
 */
final class Order
{
    public const int MAX_LINES = 50;
    public const string PAYMENT_TIME = '+30 minutes';
    public const string DELIVERY_WINDOW = '+5 minutes';
    public const string REFUND_TIME = '+14 days';

    /** @var list<DomainEvent> */
    private array $events = [];

    /**
     * @param list<OrderLine>          $lines
     * @param list<OrderStatusChange>  $history
     * @param list<OrderReturn>        $returns        oldest first
     * @param list<OrderDetailsChange> $detailsHistory oldest first
     */
    private function __construct(
        private readonly OrderId $id,
        private readonly OrderNumber $number,
        private readonly OrderOwner $owner,
        private ?AccessToken $accessToken,
        private Contact $contact,
        private ?ShippingAddress $shippingAddress,
        private readonly array $lines,
        private readonly ?OrderDiscount $discount,
        private readonly ?OrderDelivery $delivery,
        private readonly OrderTotals $totals,
        private OrderStatus $status,
        private readonly IdempotencyKey $idempotencyKey,
        private readonly RequestFingerprint $requestFingerprint,
        private readonly \DateTimeImmutable $placedAt,
        private readonly \DateTimeImmutable $paymentDeadline,
        private ?\DateTimeImmutable $paidAt,
        private ?PaymentId $paymentId,
        private ?\DateTimeImmutable $cancelledAt,
        private ?CancellationReason $cancellationReason,
        private ?\DateTimeImmutable $shippedAt,
        private ?\DateTimeImmutable $deliveredAt,
        private ?\DateTimeImmutable $returnedAt,
        private ?Refund $refund,
        private array $history,
        private readonly int $version,
        private ?TrackingNumber $trackingNumber,
        private ?BillingDetails $billingDetails,
        private array $returns,
        private ?OrderPickupPoint $pickupPoint,
        private readonly ?CartPromotionCopy $cartPromotion,
        private readonly ?CartPromotionCopy $freeDelivery,
        private array $detailsHistory,
    ) {
    }

    /**
     * A new order in the status new, to be paid by PAYMENT_TIME from now; records OrderPlaced.
     *
     * @param ?AccessToken       $accessToken    of a guest order; a customer order has none
     * @param list<OrderLine>    $lines          in the order of the cart
     * @param ?OrderDiscount     $discount       the code the order was placed with, if any
     * @param OrderDelivery      $delivery       the chosen method and its cost; every new order has one (P19)
     * @param ?BillingDetails    $billingDetails other details for the invoice than the contact and the address, if given
     * @param ?CartPromotionCopy $cartPromotion  the cart discount the order was placed with (R14)
     * @param ?CartPromotionCopy $freeDelivery   the free delivery promotion that made the delivery free
     *
     * @throws InvalidOrder no line, more than MAX_LINES, a variant twice, a guest order without a token or
     *                      a customer order with one, line discounts that do not add up to the discounts of the code
     *                      and the cart promotion, a free delivery promotion with a paid delivery, a share of the
     *                      delivery at a VAT rate no line has
     */
    public static function place(
        OrderId $id,
        OrderNumber $number,
        OrderOwner $owner,
        ?AccessToken $accessToken,
        Contact $contact,
        ?ShippingAddress $shippingAddress,
        array $lines,
        ?OrderDiscount $discount,
        OrderDelivery $delivery,
        IdempotencyKey $idempotencyKey,
        RequestFingerprint $requestFingerprint,
        \DateTimeImmutable $now,
        ?BillingDetails $billingDetails = null,
        ?OrderPickupPoint $pickupPoint = null,
        ?CartPromotionCopy $cartPromotion = null,
        ?CartPromotionCopy $freeDelivery = null,
    ): self {
        self::assertLines($lines);
        if ((null === $shippingAddress) === (null === $pickupPoint)) {
            throw new InvalidOrder('An order goes either to a shipping address or to a pickup point.');
        }
        if (null !== $pickupPoint && null === $billingDetails) {
            throw new InvalidOrder('An order to a pickup point has billing details (docs/features/checkout-delivery/spec.md, D12).');
        }
        self::assertDiscount($lines, $discount, $cartPromotion);
        if ('free_delivery' === $cartPromotion?->kind() || (null !== $freeDelivery && ('free_delivery' !== $freeDelivery->kind() || 0 !== $delivery->gross()->amount()))) {
            throw new InvalidOrder('A cart discount is a percent or an amount, a free delivery promotion makes the delivery free.');
        }
        self::assertDelivery($lines, $delivery);
        if ($owner->isGuest() !== (null !== $accessToken)) {
            throw new InvalidOrder('A guest order has an access token, a customer order has none.');
        }
        $history = [new OrderStatusChange(null, OrderStatus::New, $now, StatusActor::customer(), null)];
        $order = new self($id, $number, $owner, $accessToken, $contact, $shippingAddress, $lines, $discount, $delivery, OrderTotals::of($lines, $delivery), OrderStatus::New, $idempotencyKey, $requestFingerprint, $now, $now->modify(self::PAYMENT_TIME), null, null, null, null, null, null, null, null, $history, 1, null, $billingDetails, [], $pickupPoint, $cartPromotion, $freeDelivery, []);
        $order->events[] = new OrderPlaced($id->toString(), $now);

        return $order;
    }

    /**
     * The order as stored, without events. The lines keep their stored values; nothing is computed anew.
     *
     * @param list<OrderLine>          $lines          in their positions
     * @param ?OrderDelivery           $delivery       null for an order placed before the delivery (P17)
     * @param list<OrderStatusChange>  $history        oldest first
     * @param ?TrackingNumber          $trackingNumber the number of the shipment, if staff wrote one
     * @param ?Refund                  $refund         the refund of a cancellation by staff of a paid order
     * @param list<OrderReturn>        $returns        oldest first
     * @param list<OrderDetailsChange> $detailsHistory oldest first
     */
    public static function reconstitute(
        OrderId $id,
        OrderNumber $number,
        OrderOwner $owner,
        ?AccessToken $accessToken,
        Contact $contact,
        ?ShippingAddress $shippingAddress,
        array $lines,
        ?OrderDiscount $discount,
        ?OrderDelivery $delivery,
        OrderStatus $status,
        IdempotencyKey $idempotencyKey,
        RequestFingerprint $requestFingerprint,
        \DateTimeImmutable $placedAt,
        \DateTimeImmutable $paymentDeadline,
        ?\DateTimeImmutable $paidAt,
        ?PaymentId $paymentId,
        ?\DateTimeImmutable $cancelledAt,
        ?CancellationReason $cancellationReason,
        ?\DateTimeImmutable $shippedAt,
        ?\DateTimeImmutable $deliveredAt,
        ?\DateTimeImmutable $returnedAt,
        ?Refund $refund,
        array $history,
        int $version,
        ?TrackingNumber $trackingNumber = null,
        ?BillingDetails $billingDetails = null,
        array $returns = [],
        ?OrderPickupPoint $pickupPoint = null,
        ?CartPromotionCopy $cartPromotion = null,
        ?CartPromotionCopy $freeDelivery = null,
        array $detailsHistory = [],
    ): self {
        return new self($id, $number, $owner, $accessToken, $contact, $shippingAddress, $lines, $discount, $delivery, OrderTotals::of($lines, $delivery), $status, $idempotencyKey, $requestFingerprint, $placedAt, $paymentDeadline, $paidAt, $paymentId, $cancelledAt, $cancellationReason, $shippedAt, $deliveredAt, $returnedAt, $refund, $history, $version, $trackingNumber, $billingDetails, $returns, $pickupPoint, $cartPromotion, $freeDelivery, $detailsHistory);
    }

    /**
     * Whether a request with this fingerprint is this placement repeated with the same key: the same cart and the
     * same content.
     */
    public function isReplayOf(RequestFingerprint $fingerprint): bool
    {
        return $this->requestFingerprint->equals($fingerprint);
    }

    /**
     * Whether the claim reaches this order: a guest by the token of a guest order (compared in constant time),
     * a customer by the id of a customer order. Any other combination is refused.
     */
    public function grantsAccess(AccessClaim $claim): bool
    {
        return self::accessGranted($this->owner, $this->accessToken, $claim);
    }

    /**
     * The rule of grantsAccess for the owner and the token of an order read without the aggregate.
     */
    public static function accessGranted(OrderOwner $owner, ?AccessToken $accessToken, AccessClaim $claim): bool
    {
        $token = $claim->token();
        if (null !== $token) {
            return null !== $accessToken && $accessToken->matches($token);
        }

        return !$owner->isGuest() && $owner->customerId() === $claim->customerId();
    }

    /**
     * Whether a payment can be started now: the order is new and its deadline has not come.
     */
    public function isPayable(\DateTimeImmutable $now): bool
    {
        return self::payableAt($this->status, $this->paymentDeadline, $now);
    }

    /**
     * The rule of isPayable for the status and the deadline of an order read without the aggregate.
     */
    public static function payableAt(OrderStatus $status, \DateTimeImmutable $paymentDeadline, \DateTimeImmutable $now): bool
    {
        return OrderStatus::New === $status && $now < $paymentDeadline;
    }

    /**
     * A payment of the order succeeded at the provider at $executedAt (the moment the provider signed), and the news
     * of it arrived $now. A new order is paid if the payment was executed by the deadline (inclusive); one executed
     * later leaves it new. An order paid before (also shipped, delivered or returned) or cancelled stays as it is.
     * The amount is checked only when it pays the order: the payment takes it from the order, so another one is
     * a logic error.
     *
     * @throws InvalidOrder the amount or the currency is not the gross total of the order (with the delivery)
     */
    public function markPaid(PaymentId $paymentId, int $amount, string $currency, \DateTimeImmutable $executedAt, \DateTimeImmutable $now): PaymentResult
    {
        if (OrderStatus::Cancelled === $this->status) {
            return PaymentResult::OrderCancelled;
        }
        if ($this->status->isPaidFor()) {
            return null !== $this->paymentId && $this->paymentId->equals($paymentId) ? PaymentResult::AlreadyPaid : PaymentResult::PaidByAnotherPayment;
        }
        if ($executedAt > $this->paymentDeadline) {
            return PaymentResult::PaidAfterDeadline;
        }
        $gross = $this->totals->gross();
        if ($amount !== $gross->amount() || $currency !== $gross->currency()->value) {
            throw new InvalidOrder('A payment pays the gross total of the order in its currency.');
        }

        $this->changeStatus(OrderStatus::Paid, $now, StatusActor::system(), null);
        $this->paidAt = $now;
        $this->paymentId = $paymentId;
        $this->events[] = new OrderPaid($this->id->toString(), $now);

        return PaymentResult::Paid;
    }

    /**
     * Cancels a new order still unpaid once the deadline and the window for the webhooks after it have passed
     * (expiryDueAt()); records OrderCancelled. Any order but a new one is left as it is.
     */
    public function expireUnpaid(\DateTimeImmutable $now): ExpiryResult
    {
        if (OrderStatus::New !== $this->status) {
            return ExpiryResult::NotApplicable;
        }
        if ($now < $this->expiryDueAt()) {
            return ExpiryResult::TooEarly;
        }

        $this->changeStatus(OrderStatus::Cancelled, $now, StatusActor::system(), null);
        $this->cancelledAt = $now;
        $this->cancellationReason = CancellationReason::PaymentTimeout;
        $this->events[] = new OrderCancelled($this->id->toString(), CancellationReason::PaymentTimeout->value, $now);

        return ExpiryResult::Cancelled;
    }

    /**
     * A staff member shipped the paid order, with the tracking number of the shipment if there is one; records
     * OrderShipped (it does not carry the number: the email reads it from the order). The caller commits its
     * reservation.
     *
     * @throws InvalidOrderInput         the note breaks the rules of StaffNote
     * @throws OrderTransitionNotAllowed
     */
    public function ship(StaffActor $staff, ?string $note, ?TrackingNumber $trackingNumber, \DateTimeImmutable $now): void
    {
        $note = StaffNote::optional($note);
        $this->assertAllowed(StaffTransition::Ship);

        $this->changeStatus(OrderStatus::Shipped, $now, StatusActor::staff($staff), $note);
        $this->shippedAt = $now;
        $this->trackingNumber = $trackingNumber;
        $this->events[] = new OrderShipped($this->id->toString(), $now);
    }

    /**
     * Adds, replaces or removes (null) the tracking number of a shipped or delivered order (P18). No event, no entry
     * of the history: the customer is not told again, and the order does not record who changed the number.
     *
     * @throws TrackingNumberNotChangeable the order is neither shipped nor delivered
     */
    public function changeTrackingNumber(?TrackingNumber $trackingNumber): void
    {
        if (!$this->status->allowsTrackingNumberChange()) {
            throw new TrackingNumberNotChangeable();
        }

        $this->trackingNumber = $trackingNumber;
    }

    /**
     * A staff member corrects the contact, the shipping address or the pickup point and the billing details before the
     * shipment (docs/features/order-edit/spec.md). The delivery method does not change, so an order to a pickup point
     * takes only another point (null keeps its point) and keeps billing details, a courier order only an address. The
     * changed fields go to the history of the details with their values before and after; corrected details equal to
     * the stored ones change nothing. The invoice is issued at the shipment from the details the order has then. A new
     * e-mail address of a guest order is refused before its payment and replaces its access token after it, with
     * GuestOrderEmailCorrected for the link to the new address (E10): the caller publishes the released events.
     *
     * @return bool whether anything changed
     *
     * @throws OrderDetailsNotChangeable the order is past the shipment or cancelled, or its personal data were removed
     * @throws InvalidOrderDetails       the details do not fit the kind of the delivery
     */
    public function changeDetails(StaffActor $staff, Contact $contact, ?ShippingAddress $shippingAddress, ?OrderPickupPoint $pickupPoint, ?BillingDetails $billingDetails, \DateTimeImmutable $now): bool
    {
        $this->assertDetailsChangeable();
        if (null !== $this->pickupPoint) {
            if (null !== $shippingAddress) {
                throw InvalidOrderDetails::addressWithPickupPoint('street');
            }
            if (null === $billingDetails) {
                throw InvalidOrderDetails::billingForPickupPoint();
            }
            $pickupPoint ??= $this->pickupPoint;
        } else {
            if (null !== $pickupPoint) {
                throw InvalidOrderDetails::pickupPointOfCourierOrder();
            }
            if (null === $shippingAddress) {
                throw InvalidOrderDetails::addressMissing('street');
            }
        }

        $after = new OrderDetails($contact, $shippingAddress, $pickupPoint, $billingDetails);
        $changes = $this->details()->changesTo($after);
        if ([] === $changes) {
            return false;
        }
        // Another mailbox, not another spelling: the case of the letters alone keeps the token (E10).
        $newAddress = $this->owner->isGuest()
            && mb_strtolower($this->contact->email()->toString()) !== mb_strtolower($contact->email()->toString());
        if ($newAddress && !$this->emailChangeable()) {
            throw InvalidOrderDetails::guestEmailBeforePayment();
        }
        $this->contact = $contact;
        $this->shippingAddress = $shippingAddress;
        $this->pickupPoint = $pickupPoint;
        $this->billingDetails = $billingDetails;
        $this->detailsHistory[] = new OrderDetailsChange($now, $staff, $changes);
        if ($newAddress) {
            // The old address may have got the link of the order: its token stops opening it, the new one goes to the
            // corrected address (E10). The event names the correction, never the token or the address.
            $this->accessToken = AccessToken::generate();
            $this->events[] = new GuestOrderEmailCorrected($this->id->toString(), \count($this->detailsHistory) - 1, $now);
        }

        return true;
    }

    /**
     * Whether a correction may change the e-mail address. Not that of a guest order before its payment: the guest pays
     * with the token of the placement, which a new address replaces (E10); a customer order has no token.
     */
    public function emailChangeable(): bool
    {
        return !$this->owner->isGuest() || OrderStatus::New !== $this->status;
    }

    /**
     * @throws OrderDetailsNotChangeable the order is past the shipment or cancelled, or its personal data were removed
     */
    public function assertDetailsChangeable(): void
    {
        if (!$this->status->allowsDetailsChange()) {
            throw OrderDetailsNotChangeable::status();
        }
        if ($this->contact->isAnonymized()) {
            throw OrderDetailsNotChangeable::personalDataRemoved();
        }
    }

    /**
     * Whether staff may correct the details now: the status allows it and the personal data are still there.
     */
    public function detailsChangeable(): bool
    {
        return $this->status->allowsDetailsChange() && !$this->contact->isAnonymized();
    }

    /**
     * Whether the order goes to a pickup point (else to a shipping address).
     */
    public function goesToPickupPoint(): bool
    {
        return null !== $this->pickupPoint;
    }

    /**
     * The details staff may correct, as the order has them now.
     */
    public function details(): OrderDetails
    {
        return new OrderDetails($this->contact, $this->shippingAddress, $this->pickupPoint, $this->billingDetails);
    }

    /**
     * @return list<OrderDetailsChange> oldest first
     */
    public function detailsHistory(): array
    {
        return $this->detailsHistory;
    }

    /**
     * A staff member marked the shipped order delivered. No event: the customer gets no email about it.
     *
     * @throws InvalidOrderInput         the note breaks the rules of StaffNote
     * @throws OrderTransitionNotAllowed
     */
    public function deliver(StaffActor $staff, ?string $note, \DateTimeImmutable $now): void
    {
        $note = StaffNote::optional($note);
        $this->assertAllowed(StaffTransition::Deliver);

        $this->changeStatus(OrderStatus::Delivered, $now, StatusActor::staff($staff), $note);
        $this->deliveredAt = $now;
    }

    /**
     * A staff member cancelled the new or the paid order before shipping it, with a note (P2). The payment of a paid
     * order stays recorded and its refund is due; a new order has nothing to refund (a payment arriving later is
     * flagged for a refund by Payment). Records OrderCancelled. The caller releases its reservation, and for a new
     * order also what its expiry releases.
     *
     * @return bool whether the order was paid, so its refund is due
     *
     * @throws InvalidOrderInput         no note, or one breaking the rules of StaffNote
     * @throws OrderTransitionNotAllowed
     */
    public function cancel(StaffActor $staff, ?string $note, \DateTimeImmutable $now): bool
    {
        $note = StaffNote::required($note);
        $this->assertAllowed(StaffTransition::Cancel);
        $refund = $this->cancellationRefund($now);

        $this->changeStatus(OrderStatus::Cancelled, $now, StatusActor::staff($staff), $note);
        $this->cancelledAt = $now;
        $this->cancellationReason = CancellationReason::Staff;
        $this->refund = $refund;
        $this->events[] = new OrderCancelled($this->id->toString(), CancellationReason::Staff->value, $now);

        return null !== $refund;
    }

    /**
     * A staff member received goods of the shipped (undelivered, came back whole) or delivered order back, with a note:
     * the given pieces of its lines (a line left out returns none), or every piece still to return without
     * $quantities. The return keeps its pieces and makes the refund of returnRefund() due. Once every piece came back,
     * the order is returned; before that its status stays and the return is in its list only. Records OrderReturned.
     * The goods do not go back on the stock by themselves.
     *
     * @param list<ReturnedQuantity>|null $quantities null for every piece still to return
     * @param ?string                     $requestId  the request of the customer the return accepts, if any
     *
     * @throws InvalidOrderInput         no note, or one breaking the rules of StaffNote
     * @throws OrderTransitionNotAllowed
     * @throws InvalidReturnQuantities
     */
    public function registerReturn(OrderReturnId $returnId, StaffActor $staff, ?string $note, \DateTimeImmutable $now, ?array $quantities = null, ?string $requestId = null): OrderReturn
    {
        $note = StaffNote::required($note);
        $refund = $this->returnRefund($quantities);
        $returned = $this->returnedNow($quantities);

        $return = OrderReturn::register($returnId, \count($this->returns) + 1, $now, $staff, $note, $returned, Refund::due($refund, self::refundDueAt($now)), $requestId);
        $this->returns[] = $return;
        if ($this->isReturnedInFull()) {
            $this->changeStatus(OrderStatus::Returned, $now, StatusActor::staff($staff), $note);
            $this->returnedAt = $now;
        }
        $this->events[] = new OrderReturned($this->id->toString(), $returnId->toString(), $now);

        return $return;
    }

    /**
     * What a return of these pieces of the lines (every piece still to return without $quantities) would refund,
     * without registering it (D7 of docs/features/invoicing/spec.md): for each line the value of all its pieces returned
     * with this return minus the value of those returned before, the value being the gross of the line after the
     * discount × pieces / ordered, rounded half up (so the refunds of a line never add up to more than its gross), and
     * the delivery only when after this return every piece of every line came back.
     *
     * @param list<ReturnedQuantity>|null $quantities null for every piece still to return
     *
     * @throws OrderTransitionNotAllowed the status does not allow a return
     * @throws InvalidReturnQuantities
     */
    public function returnRefund(?array $quantities): Money
    {
        $this->assertAllowed(StaffTransition::Return);
        $returned = $this->returnedNow($quantities);

        $refund = Money::zero($this->totals->currency());
        $everything = true;
        foreach ($this->lines as $line) {
            $before = $this->returnedQuantityOf($line->variantId());
            $after = $before + ($returned[$line->variantId()->toString()] ?? 0);
            $refund = $refund->add(Money::of(self::refundOf($line, $after) - self::refundOf($line, $before), $refund->currency()));
            $everything = $everything && $after === $line->quantity();
        }
        if ($everything && null !== $this->delivery) {
            $refund = $refund->add($this->delivery->gross());
        }

        return $refund;
    }

    /**
     * A staff member transferred a pending refund (outside the system): the one of the given return, or without it the
     * one of the cancellation. The status and the history stay.
     *
     * @throws InvalidOrderInput the note breaks the rules of StaffNote
     * @throws RefundNotPending  no such refund, or it is completed already
     */
    public function completeRefund(StaffActor $staff, ?string $note, \DateTimeImmutable $now, ?OrderReturnId $returnId = null): void
    {
        $note = StaffNote::optional($note);
        if (null === $returnId) {
            if (null === $this->refund) {
                throw new RefundNotPending();
            }
            $this->refund = $this->refund->complete($staff, $note, $now);

            return;
        }
        $position = $this->positionOf($returnId) ?? throw new RefundNotPending();
        $return = $this->returns[$position];
        $this->returns = array_values(array_replace($this->returns, [$position => $return->withRefund($return->refund()->complete($staff, $note, $now))]));
    }

    /**
     * A staff member put the goods of a return back on the stock: how many of the pieces of each line returned with it
     * are fit for sale (a line left out takes none; none at all closes it too). Once per return; the status, the
     * history and the lines stay, and no event is recorded (the stock itself is received by the caller).
     *
     * @param list<ReturnedQuantity> $quantities
     *
     * @throws ReturnNotRestockable no such return, or its goods were put back already
     * @throws InvalidOrderInput    a variant of no line or twice, a quantity below 0 or over the pieces of the line
     *                              returned with it, a note breaking the rules of StaffNote
     */
    public function restockReturn(StaffActor $staff, OrderReturnId $returnId, array $quantities, ?string $note, \DateTimeImmutable $now): ReturnRestock
    {
        $position = $this->positionOf($returnId);
        if (null === $position || null !== $this->returns[$position]->restock()) {
            throw new ReturnNotRestockable();
        }
        $return = $this->returns[$position];
        $note = StaffNote::optional($note);
        $returned = [];
        foreach ($this->lines as $line) {
            $returned[$line->variantId()->toString()] = $return->quantityOf($line->variantId());
        }
        $given = [];
        foreach ($quantities as $quantity) {
            $variantId = $quantity->variantId->toString();
            if (!\array_key_exists($variantId, $returned) || \array_key_exists($variantId, $given)) {
                throw InvalidOrderInput::restockVariant();
            }
            if ($quantity->quantity < 0 || $quantity->quantity > $returned[$variantId]) {
                throw InvalidOrderInput::restockQuantity();
            }
            $given[$variantId] = $quantity->quantity;
        }
        $taken = [];
        foreach (array_keys($returned) as $variantId) {
            $pieces = $given[$variantId] ?? 0;
            if ($pieces > 0) {
                $taken[$variantId] = $pieces;
            }
        }

        $restock = ReturnRestock::of($now, $staff, $note, $taken);
        $this->returns = array_values(array_replace($this->returns, [$position => $return->withRestock($restock)]));

        return $restock;
    }

    /**
     * From when an unpaid order is cancelled: the deadline and the window for the webhooks after it.
     */
    public function expiryDueAt(): \DateTimeImmutable
    {
        return $this->paymentDeadline->modify(self::DELIVERY_WINDOW);
    }

    /**
     * @return list<DomainEvent>
     */
    public function releaseEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function id(): OrderId
    {
        return $this->id;
    }

    public function number(): OrderNumber
    {
        return $this->number;
    }

    public function owner(): OrderOwner
    {
        return $this->owner;
    }

    public function accessToken(): ?AccessToken
    {
        return $this->accessToken;
    }

    public function contact(): Contact
    {
        return $this->contact;
    }

    /**
     * Null for an order to a pickup point.
     */
    public function shippingAddress(): ?ShippingAddress
    {
        return $this->shippingAddress;
    }

    /**
     * Null for an order to a shipping address.
     */
    public function pickupPoint(): ?OrderPickupPoint
    {
        return $this->pickupPoint;
    }

    /**
     * The copy of the cart discount the order was placed with; null without one.
     */
    public function cartPromotion(): ?CartPromotionCopy
    {
        return $this->cartPromotion;
    }

    /**
     * The copy of the free delivery promotion that made the delivery free; null without one.
     */
    public function freeDelivery(): ?CartPromotionCopy
    {
        return $this->freeDelivery;
    }

    /**
     * Other details for the invoice, given at the placement; null means the invoice names the contact and the address.
     */
    public function billingDetails(): ?BillingDetails
    {
        return $this->billingDetails;
    }

    /**
     * @return list<OrderLine>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function discount(): ?OrderDiscount
    {
        return $this->discount;
    }

    public function delivery(): ?OrderDelivery
    {
        return $this->delivery;
    }

    public function totals(): OrderTotals
    {
        return $this->totals;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function idempotencyKey(): IdempotencyKey
    {
        return $this->idempotencyKey;
    }

    public function requestFingerprint(): RequestFingerprint
    {
        return $this->requestFingerprint;
    }

    public function placedAt(): \DateTimeImmutable
    {
        return $this->placedAt;
    }

    public function paymentDeadline(): \DateTimeImmutable
    {
        return $this->paymentDeadline;
    }

    public function paidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function paymentId(): ?PaymentId
    {
        return $this->paymentId;
    }

    public function cancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function cancellationReason(): ?CancellationReason
    {
        return $this->cancellationReason;
    }

    public function shippedAt(): ?\DateTimeImmutable
    {
        return $this->shippedAt;
    }

    public function deliveredAt(): ?\DateTimeImmutable
    {
        return $this->deliveredAt;
    }

    public function returnedAt(): ?\DateTimeImmutable
    {
        return $this->returnedAt;
    }

    public function refund(): ?Refund
    {
        return $this->refund;
    }

    public function trackingNumber(): ?TrackingNumber
    {
        return $this->trackingNumber;
    }

    /**
     * @return list<OrderStatusChange> oldest first
     */
    public function history(): array
    {
        return $this->history;
    }

    /**
     * @return list<OrderReturn> oldest first
     */
    public function returns(): array
    {
        return $this->returns;
    }

    public function returnOf(OrderReturnId $returnId): ?OrderReturn
    {
        $position = $this->positionOf($returnId);

        return null === $position ? null : $this->returns[$position];
    }

    /**
     * @return ?array<string, int> the pieces returned by all returns by variant id, only of the lines that returned
     *                             any, in the order of the lines; null for an order without a return
     */
    public function returnedQuantities(): ?array
    {
        if ([] === $this->returns) {
            return null;
        }
        $returned = [];
        foreach ($this->lines as $line) {
            $pieces = $this->returnedQuantityOf($line->variantId());
            if ($pieces > 0) {
                $returned[$line->variantId()->toString()] = $pieces;
            }
        }

        return $returned;
    }

    /**
     * The pieces of the line of the variant that came back with all returns; 0 for an order without a return.
     */
    public function returnedQuantityOf(VariantId $variantId): int
    {
        $pieces = 0;
        foreach ($this->returns as $return) {
            $pieces += $return->quantityOf($variantId);
        }

        return $pieces;
    }

    /**
     * The pieces of the line of the variant that a return can still take: ordered minus returned.
     */
    public function returnableQuantityOf(VariantId $variantId): int
    {
        foreach ($this->lines as $line) {
            if ($line->variantId()->equals($variantId)) {
                return $line->quantity() - $this->returnedQuantityOf($variantId);
            }
        }

        return 0;
    }

    /**
     * The part of the refunds for the pieces of the line returned with all returns (returnRefund()); 0 without a
     * return.
     */
    public function returnedGrossOf(OrderLine $line): int
    {
        return self::refundOf($line, $this->returnedQuantityOf($line->variantId()));
    }

    /**
     * The part of the refund of the return for its pieces of the line: the value of the pieces returned up to it and
     * with it, minus those returned before it (returnRefund()).
     */
    public function returnedGrossOfReturn(OrderLine $line, OrderReturnId $returnId): int
    {
        $before = 0;
        foreach ($this->returns as $return) {
            $pieces = $return->quantityOf($line->variantId());
            if ($return->id()->equals($returnId)) {
                return self::refundOf($line, $before + $pieces) - self::refundOf($line, $before);
            }
            $before += $pieces;
        }

        return 0;
    }

    /**
     * Whether the refund of the return includes the delivery: the order has one and after the return every piece had
     * come back.
     */
    public function isDeliveryReturnedWith(OrderReturnId $returnId): bool
    {
        return null !== $this->delivery && null !== $this->lastReturn() && $this->isReturnedInFull() && $this->lastReturn()->id()->equals($returnId);
    }

    /**
     * Whether every piece of every line came back.
     */
    public function isReturnedInFull(): bool
    {
        foreach ($this->lines as $line) {
            if ($this->returnedQuantityOf($line->variantId()) !== $line->quantity()) {
                return false;
            }
        }

        return [] !== $this->returns;
    }

    /**
     * The due date of a refund opened at $now (of a cancellation or of a return).
     */
    public static function refundDueAt(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(self::REFUND_TIME);
    }

    /**
     * The refund a cancellation by staff at $now makes due: the whole gross of the order (with the delivery) for 14
     * days, or none when nothing was paid. cancel() makes this one due.
     */
    public function cancellationRefund(\DateTimeImmutable $now): ?Refund
    {
        return $this->status->isPaidFor() ? Refund::due($this->totals->gross(), self::refundDueAt($now)) : null;
    }

    /**
     * Where the money of the order stands (PaymentState, the only place of the rule): a pending refund first, then
     * the payment, then the refunds transferred.
     */
    public function paymentState(): PaymentState
    {
        if ([] !== $this->pendingRefunds()) {
            return PaymentState::RefundPending;
        }
        if (OrderStatus::New === $this->status) {
            return PaymentState::Awaiting;
        }
        if (null === $this->paidAt) {
            return PaymentState::Unpaid;
        }
        if (null === $this->refund && [] === $this->returns) {
            return PaymentState::Paid;
        }

        return OrderStatus::Cancelled === $this->status || OrderStatus::Returned === $this->status ? PaymentState::Refunded : PaymentState::PartiallyRefunded;
    }

    /**
     * The refunds still to transfer: the one of the cancellation and those of the returns, pending.
     *
     * @return list<Refund>
     */
    public function pendingRefunds(): array
    {
        $pending = [];
        if (null !== $this->refund && $this->refund->isPending()) {
            $pending[] = $this->refund;
        }
        foreach ($this->returns as $return) {
            if ($return->refund()->isPending()) {
                $pending[] = $return->refund();
            }
        }

        return $pending;
    }

    public function version(): int
    {
        return $this->version;
    }

    /**
     * @throws OrderTransitionNotAllowed
     */
    private function assertAllowed(StaffTransition $transition): void
    {
        if (!$this->status->allowsStaff($transition)) {
            throw new OrderTransitionNotAllowed();
        }
    }

    private function changeStatus(OrderStatus $to, \DateTimeImmutable $now, StatusActor $actor, ?string $note): void
    {
        $this->history[] = new OrderStatusChange($this->status, $to, $now, $actor, $note);
        $this->status = $to;
    }

    /**
     * @param list<OrderLine> $lines
     *
     * @throws InvalidOrder
     */
    private static function assertDiscount(array $lines, ?OrderDiscount $discount, ?CartPromotionCopy $cartPromotion): void
    {
        $sum = array_sum(array_map(static fn (OrderLine $line): int => $line->discount()->amount(), $lines));
        if ($sum !== ($discount?->amount()->amount() ?? 0) + ($cartPromotion?->amount()?->amount() ?? 0)) {
            throw new InvalidOrder('The discounts of the lines add up to the discounts of the order.');
        }
    }

    /**
     * Every share of the delivery is at the VAT rate of a line: the cost is split over the goods of the order (W3).
     *
     * @param list<OrderLine> $lines
     *
     * @throws InvalidOrder
     */
    private static function assertDelivery(array $lines, OrderDelivery $delivery): void
    {
        $rates = array_map(static fn (OrderLine $line): int => $line->unitPrice()->vatRateBp(), $lines);
        foreach ($delivery->shares() as $share) {
            if (!\in_array($share->rateBp(), $rates, true)) {
                throw new InvalidOrder('A share of the delivery is at the VAT rate of a line of the order.');
            }
        }
    }

    /**
     * The refund of these returned pieces of the line: its gross after the discount × pieces / ordered, rounded half up.
     */
    private static function refundOf(OrderLine $line, int $pieces): int
    {
        $ordered = $line->quantity();

        // Half up for non-negative amounts: floor(gross × pieces / ordered + 1/2), in integers.
        return intdiv(2 * $line->lineGross()->amount() * $pieces + $ordered, 2 * $ordered);
    }

    /**
     * The pieces returned now by variant id of the lines that return any, in the order of the lines: the given ones, or
     * every piece still to return without $quantities. A shipped order (an undelivered parcel) comes back whole.
     *
     * @param list<ReturnedQuantity>|null $quantities
     *
     * @return array<string, int>
     *
     * @throws InvalidReturnQuantities a variant of no line or twice, a quantity below 0 or over the pieces still to
     *                                 return, no piece at all, a part of a shipped order
     */
    private function returnedNow(?array $quantities): array
    {
        $returnable = [];
        foreach ($this->lines as $line) {
            $returnable[$line->variantId()->toString()] = $this->returnableQuantityOf($line->variantId());
        }
        $given = $returnable;
        if (null !== $quantities) {
            $given = [];
            foreach ($quantities as $index => $quantity) {
                $variantId = $quantity->variantId->toString();
                if (!\array_key_exists($variantId, $returnable)) {
                    throw InvalidReturnQuantities::unknownVariant($index);
                }
                if (\array_key_exists($variantId, $given)) {
                    throw InvalidReturnQuantities::repeatedVariant($index);
                }
                if ($quantity->quantity < 0 || $quantity->quantity > $returnable[$variantId]) {
                    throw InvalidReturnQuantities::quantity($index);
                }
                $given[$variantId] = $quantity->quantity;
            }
        }
        $returned = [];
        foreach (array_keys($returnable) as $variantId) {
            if (($given[$variantId] ?? 0) > 0) {
                $returned[$variantId] = $given[$variantId];
            }
        }
        if ([] === $returned) {
            throw InvalidReturnQuantities::nothingReturned();
        }
        if (OrderStatus::Shipped === $this->status && $returned !== array_filter($returnable, static fn (int $pieces): bool => $pieces > 0)) {
            throw InvalidReturnQuantities::undeliveredInPart();
        }

        return $returned;
    }

    private function positionOf(OrderReturnId $returnId): ?int
    {
        foreach ($this->returns as $position => $return) {
            if ($return->id()->equals($returnId)) {
                return $position;
            }
        }

        return null;
    }

    private function lastReturn(): ?OrderReturn
    {
        return [] === $this->returns ? null : $this->returns[\count($this->returns) - 1];
    }

    /**
     * @param list<OrderLine> $lines
     *
     * @throws InvalidOrder
     */
    private static function assertLines(array $lines): void
    {
        $count = \count($lines);
        if ($count < 1 || $count > self::MAX_LINES) {
            throw new InvalidOrder(\sprintf('An order has 1 to %d lines.', self::MAX_LINES));
        }
        $variants = [];
        foreach ($lines as $line) {
            $key = $line->variantId()->toString();
            if (isset($variants[$key])) {
                throw new InvalidOrder('A variant is in one line of an order only.');
            }
            $variants[$key] = true;
        }
    }
}
