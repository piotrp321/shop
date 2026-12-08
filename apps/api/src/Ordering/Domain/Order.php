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
 * cancellation of a paid order by staff creates the refund of the gross total with the delivery (P13); a return keeps
 * the returned quantities of the lines and creates the refund of their value, with the delivery only when everything
 * comes back (returnRefund(), D7 of docs/features/invoicing/spec.md). The refund is due REFUND_TIME later, and staff
 * then mark it completed. Every change of the status appends an entry to the history, which is never rewritten.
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
     * @param list<OrderLine>         $lines
     * @param list<OrderStatusChange> $history
     * @param ?array<string, int>     $returnedQuantities the pieces returned by variant id, of the lines that returned any,
     *                                                    in the order of the lines; null until the return
     */
    private function __construct(
        private readonly OrderId $id,
        private readonly OrderNumber $number,
        private readonly OrderOwner $owner,
        private readonly ?AccessToken $accessToken,
        private readonly Contact $contact,
        private readonly ShippingAddress $shippingAddress,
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
        private ?ReturnRestock $restock,
        private readonly ?BillingDetails $billingDetails,
        private ?array $returnedQuantities,
    ) {
    }

    /**
     * A new order in the status new, to be paid by PAYMENT_TIME from now; records OrderPlaced.
     *
     * @param ?AccessToken    $accessToken    of a guest order; a customer order has none
     * @param list<OrderLine> $lines          in the order of the cart
     * @param ?OrderDiscount  $discount       the code the order was placed with, if any
     * @param OrderDelivery   $delivery       the chosen method and its cost; every new order has one (P19)
     * @param ?BillingDetails $billingDetails other details for the invoice than the contact and the address, if given
     *
     * @throws InvalidOrder no line, more than MAX_LINES, a variant twice, a guest order without a token or
     *                      a customer order with one, line discounts that do not add up to the discount, a share
     *                      of the delivery at a VAT rate no line has
     */
    public static function place(
        OrderId $id,
        OrderNumber $number,
        OrderOwner $owner,
        ?AccessToken $accessToken,
        Contact $contact,
        ShippingAddress $shippingAddress,
        array $lines,
        ?OrderDiscount $discount,
        OrderDelivery $delivery,
        IdempotencyKey $idempotencyKey,
        RequestFingerprint $requestFingerprint,
        \DateTimeImmutable $now,
        ?BillingDetails $billingDetails = null,
    ): self {
        self::assertLines($lines);
        self::assertDiscount($lines, $discount);
        self::assertDelivery($lines, $delivery);
        if ($owner->isGuest() !== (null !== $accessToken)) {
            throw new InvalidOrder('A guest order has an access token, a customer order has none.');
        }
        $history = [new OrderStatusChange(null, OrderStatus::New, $now, StatusActor::customer(), null)];
        $order = new self($id, $number, $owner, $accessToken, $contact, $shippingAddress, $lines, $discount, $delivery, OrderTotals::of($lines, $delivery), OrderStatus::New, $idempotencyKey, $requestFingerprint, $now, $now->modify(self::PAYMENT_TIME), null, null, null, null, null, null, null, null, $history, 1, null, null, $billingDetails, null);
        $order->events[] = new OrderPlaced($id->toString(), $now);

        return $order;
    }

    /**
     * The order as stored, without events. The lines keep their stored values; nothing is computed anew.
     *
     * @param list<OrderLine>         $lines              in their positions
     * @param ?OrderDelivery          $delivery           null for an order placed before the delivery (P17)
     * @param list<OrderStatusChange> $history            oldest first
     * @param ?TrackingNumber         $trackingNumber     the number of the shipment, if staff wrote one
     * @param ?ReturnRestock          $restock            the goods of the return put back on the stock, if they were
     * @param ?array<string, int>     $returnedQuantities the pieces returned by variant id; null for an order not
     *                                                    returned, and for one returned before partial returns, which
     *                                                    is a return of every piece
     */
    public static function reconstitute(
        OrderId $id,
        OrderNumber $number,
        OrderOwner $owner,
        ?AccessToken $accessToken,
        Contact $contact,
        ShippingAddress $shippingAddress,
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
        ?ReturnRestock $restock = null,
        ?BillingDetails $billingDetails = null,
        ?array $returnedQuantities = null,
    ): self {
        if (OrderStatus::Returned === $status && null === $returnedQuantities) {
            $returnedQuantities = self::returnedOf($lines, null);
        }

        return new self($id, $number, $owner, $accessToken, $contact, $shippingAddress, $lines, $discount, $delivery, OrderTotals::of($lines, $delivery), $status, $idempotencyKey, $requestFingerprint, $placedAt, $paymentDeadline, $paidAt, $paymentId, $cancelledAt, $cancellationReason, $shippedAt, $deliveredAt, $returnedAt, $refund, $history, $version, $trackingNumber, $restock, $billingDetails, $returnedQuantities);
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
        $paid = $this->status->isPaidFor();

        $this->changeStatus(OrderStatus::Cancelled, $now, StatusActor::staff($staff), $note);
        $this->cancelledAt = $now;
        $this->cancellationReason = CancellationReason::Staff;
        if ($paid) {
            $this->refund = Refund::due($this->totals->gross(), $now->modify(self::REFUND_TIME));
        }
        $this->events[] = new OrderCancelled($this->id->toString(), CancellationReason::Staff->value, $now);

        return $paid;
    }

    /**
     * A staff member received the goods of the shipped (undelivered, came back) or delivered order back, with a note:
     * the given pieces of its lines (a line left out returns none), or every piece without $quantities. The returned
     * quantities are kept and the refund of returnRefund() is due. Once per order. Records OrderReturned. The goods do
     * not go back on the stock by themselves.
     *
     * @param list<ReturnedQuantity>|null $quantities null for the whole order
     *
     * @throws InvalidOrderInput         no note, or one breaking the rules of StaffNote
     * @throws OrderTransitionNotAllowed
     * @throws InvalidReturnQuantities
     */
    public function registerReturn(StaffActor $staff, ?string $note, \DateTimeImmutable $now, ?array $quantities = null): void
    {
        $note = StaffNote::required($note);
        $refund = $this->returnRefund($quantities);

        $this->changeStatus(OrderStatus::Returned, $now, StatusActor::staff($staff), $note);
        $this->returnedAt = $now;
        $this->returnedQuantities = self::returnedOf($this->lines, $quantities);
        $this->refund = Refund::due($refund, $now->modify(self::REFUND_TIME));
        $this->events[] = new OrderReturned($this->id->toString(), $now);
    }

    /**
     * What a return of these pieces of the lines (every piece without $quantities) would refund, without registering
     * it (D7 of docs/features/invoicing/spec.md): the gross of each line after the discount × returned / ordered,
     * rounded half up (the full quantity is the full value), and the delivery only when every piece of every line comes
     * back.
     *
     * @param list<ReturnedQuantity>|null $quantities null for the whole order
     *
     * @throws OrderTransitionNotAllowed the status does not allow a return
     * @throws InvalidReturnQuantities
     */
    public function returnRefund(?array $quantities): Money
    {
        $this->assertAllowed(StaffTransition::Return);
        $returned = self::returnedOf($this->lines, $quantities);

        $refund = Money::zero($this->totals->currency());
        $everything = true;
        foreach ($this->lines as $line) {
            $pieces = $returned[$line->variantId()->toString()] ?? 0;
            $refund = $refund->add(Money::of(self::refundOf($line, $pieces), $refund->currency()));
            $everything = $everything && $pieces === $line->quantity();
        }
        if ($everything && null !== $this->delivery) {
            $refund = $refund->add($this->delivery->gross());
        }

        return $refund;
    }

    /**
     * A staff member transferred the pending refund (outside the system). The status and the history stay.
     *
     * @throws InvalidOrderInput the note breaks the rules of StaffNote
     * @throws RefundNotPending  no refund, or it is completed already
     */
    public function completeRefund(StaffActor $staff, ?string $note, \DateTimeImmutable $now): void
    {
        $note = StaffNote::optional($note);
        if (null === $this->refund) {
            throw new RefundNotPending();
        }

        $this->refund = $this->refund->complete($staff, $note, $now);
    }

    /**
     * A staff member put the goods of the returned order back on the stock: how many of the returned pieces of each
     * line are fit for sale (a line left out takes none; none at all closes the return too). Once per order; the
     * status, the history and the lines stay, and no event is recorded (the stock itself is received by the caller).
     *
     * @param list<ReturnedQuantity> $quantities
     *
     * @throws ReturnNotRestockable the order is not returned, or its goods were put back already
     * @throws InvalidOrderInput    a variant of no line or twice, a quantity below 0 or over the returned pieces of the
     *                              line, a note breaking the rules of StaffNote
     */
    public function restockReturn(StaffActor $staff, array $quantities, ?string $note, \DateTimeImmutable $now): void
    {
        if (OrderStatus::Returned !== $this->status || null !== $this->restock) {
            throw new ReturnNotRestockable();
        }
        $note = StaffNote::optional($note);
        $ordered = [];
        foreach ($this->lines as $line) {
            $ordered[$line->variantId()->toString()] = $this->returnedQuantityOf($line->variantId());
        }
        $given = [];
        foreach ($quantities as $quantity) {
            $variantId = $quantity->variantId->toString();
            if (!\array_key_exists($variantId, $ordered) || \array_key_exists($variantId, $given)) {
                throw InvalidOrderInput::restockVariant();
            }
            if ($quantity->quantity < 0 || $quantity->quantity > $ordered[$variantId]) {
                throw InvalidOrderInput::restockQuantity();
            }
            $given[$variantId] = $quantity->quantity;
        }
        $taken = [];
        foreach (array_keys($ordered) as $variantId) {
            $pieces = $given[$variantId] ?? 0;
            if ($pieces > 0) {
                $taken[$variantId] = $pieces;
            }
        }

        $this->restock = ReturnRestock::of($now, $staff, $note, $taken);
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

    public function shippingAddress(): ShippingAddress
    {
        return $this->shippingAddress;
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

    public function restock(): ?ReturnRestock
    {
        return $this->restock;
    }

    /**
     * @return ?array<string, int> the pieces returned by variant id, only of the lines that returned any, in the order
     *                             of the lines; null for an order not returned
     */
    public function returnedQuantities(): ?array
    {
        return $this->returnedQuantities;
    }

    /**
     * The pieces of the line of the variant that came back; 0 for an order not returned.
     */
    public function returnedQuantityOf(VariantId $variantId): int
    {
        return $this->returnedQuantities[$variantId->toString()] ?? 0;
    }

    /**
     * The part of the refund for the returned pieces of the line (returnRefund()); 0 for an order not returned.
     */
    public function returnedGrossOf(OrderLine $line): int
    {
        return self::refundOf($line, $this->returnedQuantityOf($line->variantId()));
    }

    /**
     * Whether the refund includes the delivery: the order has one and every piece came back.
     */
    public function isDeliveryReturned(): bool
    {
        return null !== $this->delivery && $this->isReturnedInFull();
    }

    /**
     * Whether every piece of every line came back.
     */
    public function isReturnedInFull(): bool
    {
        return null !== $this->returnedQuantities && $this->returnedQuantities === self::returnedOf($this->lines, null);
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
    private static function assertDiscount(array $lines, ?OrderDiscount $discount): void
    {
        $sum = array_sum(array_map(static fn (OrderLine $line): int => $line->discount()->amount(), $lines));
        if ($sum !== ($discount?->amount()->amount() ?? 0)) {
            throw new InvalidOrder('The discounts of the lines add up to the discount of the order.');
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
     * The returned pieces by variant id of the lines that returned any, in the order of the lines: the given ones, or
     * every piece without $quantities.
     *
     * @param list<OrderLine>             $lines
     * @param list<ReturnedQuantity>|null $quantities
     *
     * @return array<string, int>
     *
     * @throws InvalidReturnQuantities a variant of no line or twice, a quantity below 0 or over the line, no piece at all
     */
    private static function returnedOf(array $lines, ?array $quantities): array
    {
        $ordered = [];
        foreach ($lines as $line) {
            $ordered[$line->variantId()->toString()] = $line->quantity();
        }
        if (null === $quantities) {
            return $ordered;
        }
        $given = [];
        foreach ($quantities as $index => $quantity) {
            $variantId = $quantity->variantId->toString();
            if (!\array_key_exists($variantId, $ordered)) {
                throw InvalidReturnQuantities::unknownVariant($index);
            }
            if (\array_key_exists($variantId, $given)) {
                throw InvalidReturnQuantities::repeatedVariant($index);
            }
            if ($quantity->quantity < 0 || $quantity->quantity > $ordered[$variantId]) {
                throw InvalidReturnQuantities::quantity($index);
            }
            $given[$variantId] = $quantity->quantity;
        }
        $returned = [];
        foreach (array_keys($ordered) as $variantId) {
            if (($given[$variantId] ?? 0) > 0) {
                $returned[$variantId] = $given[$variantId];
            }
        }
        if ([] === $returned) {
            throw InvalidReturnQuantities::nothingReturned();
        }

        return $returned;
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
