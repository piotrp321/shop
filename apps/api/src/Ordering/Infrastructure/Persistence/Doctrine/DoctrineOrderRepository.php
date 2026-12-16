<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\CancellationReason;
use App\Ordering\Domain\CartPromotionCopy;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\IdempotencyKeyReused;
use App\Ordering\Domain\LineAmounts;
use App\Ordering\Domain\Money;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDelivery;
use App\Ordering\Domain\OrderDeliveryShare;
use App\Ordering\Domain\OrderDetailsChange;
use App\Ordering\Domain\OrderDiscount;
use App\Ordering\Domain\OrderDiscountKind;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturn;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\OrderStatusChange;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\PriceCopy;
use App\Ordering\Domain\ProductId;
use App\Ordering\Domain\PromotionCopy;
use App\Ordering\Domain\Refund;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ReturnRestock;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\StatusActor;
use App\Ordering\Domain\StatusActorType;
use App\Ordering\Domain\TrackingNumber;
use App\Ordering\Domain\VariantId;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderDeliveryVatRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderDetailsChangeRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderLineRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderReturnRecord;
use App\Ordering\Infrastructure\Persistence\Doctrine\Record\OrderStatusChangeRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

/**
 * Maps the Order aggregate to and from its records, in the transaction of command.bus. Every write flushes at once:
 * in PlaceOrder the order is written last, so the flushes of the nested commands of Cart and Inventory have nothing
 * of Ordering to write.
 *
 * A second order with the Idempotency-Key of another (a placement from another cart that ran at the same time) is
 * refused by the unique index; the violation becomes IdempotencyKeyReused. It closes the EntityManager, like every
 * failed flush, so the transaction ends with it.
 *
 * The history of the statuses is written with the order: the entries the aggregate has beyond the stored rows are
 * added in their positions (rows are never changed). Lines, the shares of the delivery by VAT rate and history entries
 * are immutable, so a record of them already in the identity map is never stale. The copy of the delivery and its
 * shares are written only when the order is added; an order stored without a delivery (before it) is read with none.
 * The tracking number of the shipment is written with the other changes (it is set by the shipment and corrected after it).
 * The returns are rows of their own (OrderReturnRecord): a new one is added after the versioned UPDATE, like the
 * history; an existing one changes only by the completion of its refund and its restock. A save that changes no
 * column of the order (a restock) raises its version itself, so every change of the aggregate moves its version.
 * The details staff correct before the shipment (contact, address, pickup point, billing details) are written only with
 * a new entry of their history, which is appended like the history of the statuses.
 * The contact and the address are read as stored, without the rule of texts (spec api-input-contract, E7).
 */
final readonly class DoctrineOrderRepository implements OrderRepository
{
    /** Values of ordering_order.owner_type. */
    public const string GUEST = 'guest';
    public const string CUSTOMER = 'customer';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(Order $order): void
    {
        $record = new OrderRecord($order->id()->toString());
        $this->write($order, $record);
        foreach ($order->lines() as $position => $line) {
            $lineRecord = new OrderLineRecord(Uuid::v7()->toRfc4122(), $record, $position, $line->variantId()->toString());
            $lineRecord->productId = $line->productId()->toString();
            $lineRecord->productName = $line->productName();
            $lineRecord->variantLabel = $line->variantLabel();
            $lineRecord->sku = $line->sku();
            $lineRecord->quantity = $line->quantity();
            $lineRecord->unitNet = $line->unitPrice()->net()->amount();
            $lineRecord->unitVat = $line->unitPrice()->vat()->amount();
            $lineRecord->unitGross = $line->unitPrice()->gross()->amount();
            $lineRecord->vatRateBp = $line->unitPrice()->vatRateBp();
            $lineRecord->taxClass = $line->unitPrice()->taxClass();
            $lineRecord->lineNet = $line->lineNet()->amount();
            $lineRecord->lineVat = $line->lineVat()->amount();
            $lineRecord->lineGross = $line->lineGross()->amount();
            $lineRecord->discountGross = $line->discount()->amount();
            $promotion = $line->promotion();
            $lineRecord->promotionId = $promotion?->promotionId();
            $lineRecord->promotionName = $promotion?->name();
            $lineRecord->promotionPercentOff = $promotion?->percentOff();
            $lineRecord->promotionAmountOff = $promotion?->amountOff();
            $lineRecord->regularUnitGross = $promotion?->regularUnitGross()->amount();
            $record->lines->add($lineRecord);
        }
        foreach ($order->delivery()?->shares() ?? [] as $share) {
            $record->deliveryShares->add(new OrderDeliveryVatRecord($record, $share->rateBp(), $share->gross()->amount(), $share->net()->amount(), $share->vat()->amount()));
        }
        $this->entityManager->persist($record);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $violation) {
            if (str_contains($violation->getMessage(), OrderRecord::IDEMPOTENCY_KEY_CONSTRAINT)) {
                throw new IdempotencyKeyReused();
            }

            throw $violation;
        }
    }

    /**
     * Writes what changes after placement: the status with its moments, the payment, the cancellation, the refunds, the
     * returns and the new entries of the history (the emails are recorded outside the order, in ordering_order_notification). The version
     * the order was read at must still be stored: the UPDATE checks it (and raises it), so of two concurrent saves
     * (e.g. paying and cancelling) only one succeeds.
     */
    public function save(Order $order): void
    {
        $record = $this->entityManager->find(OrderRecord::class, $order->id()->toString()) ?? throw new OrderNotFound();
        if ($record->version !== $order->version()) {
            throw new OrderModifiedConcurrently();
        }
        self::writeChanges($order, $record);
        if (\count($order->detailsHistory()) > $record->detailsChanges->count()) {
            self::writeDetails($order, $record);
        }
        if (!$this->rowChanged($record)) {
            $this->incrementVersion($record);
        }

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new OrderModifiedConcurrently();
        }
        // The new entries and returns only after the versioned UPDATE: a flush inserts before it updates, so a save
        // that lost the race would otherwise fail on the primary key of the history (the position the winner took) or
        // the sequence of the returns instead of the version.
        $appended = self::appendHistory($order, $record);
        $appended = self::appendDetailsHistory($order, $record) || $appended;
        if (self::appendReturns($order, $record) || $appended) {
            $this->entityManager->flush();
        }
    }

    /**
     * Reads the order from the database even when its record is in the identity map (a hint to refresh), so a read
     * later in a transaction sees what others committed meanwhile (e.g. StartPayment after it waited for the lock of
     * a payment).
     */
    public function get(OrderId $id): Order
    {
        // The returns are joined so the hint refreshes them as well: unlike the lines and the history they change.
        $record = $this->entityManager->createQueryBuilder()
            ->select('o', 'r')
            ->from(OrderRecord::class, 'o')
            ->leftJoin('o.returns', 'r')
            ->where('o.id = :id')
            ->setParameter('id', $id->toString())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        \assert(null === $record || $record instanceof OrderRecord);

        return null === $record ? throw new OrderNotFound() : self::toDomain($record);
    }

    /**
     * Locks the row of the order (SELECT … FOR UPDATE) and reads it under the lock. A record already in the identity
     * map is refreshed under the lock (a find() with a lock would return it as it was read before); whether the row
     * still exists is asked first, since a refresh of a missing row keeps the stale record. The refresh leaves the
     * lines and the history to load anew (their records are immutable) and cascades to the returns, locking them.
     */
    public function lock(OrderId $id): Order
    {
        $managed = $this->entityManager->getUnitOfWork()->tryGetById($id->toString(), OrderRecord::class);
        if (!$managed instanceof OrderRecord) {
            $record = $this->entityManager->find(OrderRecord::class, $id->toString(), LockMode::PESSIMISTIC_WRITE);

            return null === $record ? throw new OrderNotFound() : self::toDomain($record);
        }

        $exists = $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM ordering_order WHERE id = CAST(:id AS uuid) FOR UPDATE', ['id' => $id->toString()]);
        if (false === $exists) {
            throw new OrderNotFound();
        }
        $this->entityManager->refresh($managed, LockMode::PESSIMISTIC_WRITE);

        return self::toDomain($managed);
    }

    public function findByIdempotencyKey(IdempotencyKey $key): ?Order
    {
        $record = $this->entityManager->getRepository(OrderRecord::class)->findOneBy(['idempotencyKey' => $key->toString()]);

        return null === $record ? null : self::toDomain($record);
    }

    private function write(Order $order, OrderRecord $record): void
    {
        $totals = $order->totals();
        $record->number = $order->number()->toString();
        $record->ownerType = $order->owner()->isGuest() ? self::GUEST : self::CUSTOMER;
        $record->customerId = $order->owner()->customerId();
        self::writeDetails($order, $record);
        $record->currency = $totals->currency()->value;
        $record->totalNet = $totals->net()->amount();
        $record->totalVat = $totals->vat()->amount();
        $record->totalGross = $totals->gross()->amount();
        $discount = $order->discount();
        $record->discountCode = $discount?->code();
        $record->discountKind = $discount?->kind()->value;
        $record->discountValue = $discount?->value();
        $record->discountGross = $discount?->amount()->amount();
        $cartPromotion = $order->cartPromotion();
        $record->cartPromotionId = $cartPromotion?->promotionId();
        $record->cartPromotionName = $cartPromotion?->name();
        $record->cartPromotionKind = $cartPromotion?->kind();
        $record->cartPromotionValue = $cartPromotion?->value();
        $record->cartPromotionGross = $cartPromotion?->amount()?->amount();
        $record->freeDeliveryPromotionId = $order->freeDelivery()?->promotionId();
        $record->freeDeliveryPromotionName = $order->freeDelivery()?->name();
        $delivery = $order->delivery();
        $record->deliveryMethodId = $delivery?->methodId();
        $record->deliveryMethodName = $delivery?->methodName();
        $record->deliveryTrackingUrlTemplate = $delivery?->trackingUrlTemplate();
        $record->deliveryGross = $delivery?->gross()->amount() ?? 0;
        $record->deliveryNet = $delivery?->net()->amount() ?? 0;
        $record->deliveryVat = $delivery?->vat()->amount() ?? 0;
        $record->idempotencyKey = $order->idempotencyKey()->toString();
        $record->requestFingerprint = $order->requestFingerprint()->toString();
        $record->placedAt = $order->placedAt();
        $record->paymentDeadline = $order->paymentDeadline();
        self::writeChanges($order, $record);
        self::appendHistory($order, $record);
        self::appendDetailsHistory($order, $record);
        self::appendReturns($order, $record);
        $record->version = $order->version();
    }

    /**
     * The details staff may correct (docs/features/order-edit/spec.md): written with a new order and when the order
     * has a correction beyond the stored ones, never otherwise, so no other save writes back the personal data an
     * order was read with.
     */
    private static function writeDetails(Order $order, OrderRecord $record): void
    {
        $contact = $order->contact();
        $address = $order->shippingAddress();
        // The token goes with the details: a correction of the address of a guest replaces it (E10).
        $record->accessToken = $order->accessToken()?->toString();
        $record->email = $contact->email()->toString();
        $record->fullName = $contact->fullName();
        $record->phone = $contact->phone();
        $record->street = $address?->street();
        $record->postalCode = $address?->postalCode();
        $record->city = $address?->city();
        $record->country = $address?->country() ?? ShippingAddress::POLAND;
        $point = $order->pickupPoint();
        $record->pickupPoint = null === $point ? null : ['code' => $point->code(), 'name' => $point->name(), 'street' => $point->street(), 'postalCode' => $point->postalCode(), 'city' => $point->city(), 'openingHours' => $point->openingHours()];
        $billing = $order->billingDetails();
        $record->billingDetails = null === $billing ? null : ['type' => $billing->type(), 'name' => $billing->name(), 'nip' => $billing->nip(), 'street' => $billing->street(), 'postalCode' => $billing->postalCode(), 'city' => $billing->city()];
    }

    /**
     * Adds the entries of the history of the details beyond the stored ones, in their positions.
     *
     * @return bool whether any was added
     */
    private static function appendDetailsHistory(Order $order, OrderRecord $record): bool
    {
        $history = $order->detailsHistory();
        $stored = $record->detailsChanges->count();
        for ($position = $stored; $position < \count($history); ++$position) {
            $change = $history[$position];
            $record->detailsChanges->add(new OrderDetailsChangeRecord(
                $record,
                $position,
                $change->occurredAt(),
                $change->actor()->staffId(),
                $change->actor()->username(),
                array_map(
                    static fn (string $field, array $values): array => ['field' => $field, 'before' => $values[0], 'after' => $values[1]],
                    array_keys($change->changes()),
                    array_values($change->changes()),
                ),
            ));
        }

        return \count($history) > $stored;
    }

    private static function writeChanges(Order $order, OrderRecord $record): void
    {
        $record->status = $order->status()->value;
        $record->paidAt = $order->paidAt();
        $record->paymentId = $order->paymentId()?->toString();
        $record->cancelledAt = $order->cancelledAt();
        $record->cancellationReason = $order->cancellationReason()?->value;
        $record->shippedAt = $order->shippedAt();
        $record->deliveredAt = $order->deliveredAt();
        $record->returnedAt = $order->returnedAt();
        $record->trackingNumber = $order->trackingNumber()?->toString();
        $refund = $order->refund();
        $record->refundAmount = $refund?->amount()->amount();
        $record->refundDueAt = $refund?->dueAt();
        $record->refundCompletedAt = $refund?->completedAt();
        $record->refundCompletedByStaffId = $refund?->completedBy()?->staffId();
        $record->refundCompletedByUsername = $refund?->completedBy()?->username();
        $record->refundNote = $refund?->note();
        $pending = $order->pendingRefunds();
        $record->pendingRefundAmount = [] === $pending ? null : array_sum(array_map(static fn (Refund $refund): int => $refund->amount()->amount(), $pending));
        $record->pendingRefundDueAt = [] === $pending ? null : min(array_map(static fn (Refund $refund): \DateTimeImmutable => $refund->dueAt(), $pending));
        $record->paymentState = $order->paymentState()->value;
        foreach ($record->returns as $returnRecord) {
            $return = $order->returnOf(OrderReturnId::fromString($returnRecord->id));
            \assert(null !== $return);
            self::writeReturnChanges($return, $returnRecord);
        }
    }

    /**
     * The completion of the refund and the restock of a stored return, the only parts of it that change.
     */
    private static function writeReturnChanges(OrderReturn $return, OrderReturnRecord $record): void
    {
        $refund = $return->refund();
        $record->refundCompletedAt = $refund->completedAt();
        $record->refundCompletedByStaffId = $refund->completedBy()?->staffId();
        $record->refundCompletedByUsername = $refund->completedBy()?->username();
        $record->refundNote = $refund->note();
        $restock = $return->restock();
        $record->restockedAt = $restock?->restockedAt();
        $record->restockedByStaffId = $restock?->staff()->staffId();
        $record->restockedByUsername = $restock?->staff()->username();
        $record->restockNote = $restock?->note();
        $record->restockLines = null === $restock ? null : self::pieces($restock->quantities());
    }

    /**
     * Adds the returns beyond the stored ones, in their sequence.
     *
     * @return bool whether any was added
     */
    private static function appendReturns(Order $order, OrderRecord $record): bool
    {
        $returns = $order->returns();
        $stored = $record->returns->count();
        for ($position = $stored; $position < \count($returns); ++$position) {
            $return = $returns[$position];
            $returnRecord = new OrderReturnRecord(
                $return->id()->toString(),
                $record,
                $return->sequence(),
                $return->registeredAt(),
                $return->staff()->staffId(),
                $return->staff()->username(),
                $return->note(),
                self::pieces($return->quantities()),
                $return->refund()->amount()->amount(),
                $return->refund()->dueAt(),
                $return->requestId(),
            );
            self::writeReturnChanges($return, $returnRecord);
            $record->returns->add($returnRecord);
        }

        return \count($returns) > $stored;
    }

    /**
     * @param array<string, int> $quantities
     *
     * @return list<array{variantId: string, quantity: int}>
     */
    private static function pieces(array $quantities): array
    {
        return array_map(
            static fn (string $variantId, int $quantity): array => ['variantId' => $variantId, 'quantity' => $quantity],
            array_keys($quantities),
            array_values($quantities),
        );
    }

    /**
     * @param list<array{variantId: string, quantity: int}> $pieces
     *
     * @return array<string, int>
     */
    private static function quantities(array $pieces): array
    {
        $quantities = [];
        foreach ($pieces as $piece) {
            $quantities[$piece['variantId']] = $piece['quantity'];
        }

        return $quantities;
    }

    private function rowChanged(OrderRecord $record): bool
    {
        // Relies on flush() running right after it in save(): recomputeSingleEntityChangeSet is an API meant for flush listeners.
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->recomputeSingleEntityChangeSet($this->entityManager->getClassMetadata(OrderRecord::class), $record);

        return [] !== $unitOfWork->getEntityChangeSet($record);
    }

    private function incrementVersion(OrderRecord $record): void
    {
        $affected = $this->entityManager->getConnection()->executeStatement(
            'UPDATE ordering_order SET version = version + 1 WHERE id = :id AND version = :version',
            ['id' => $record->id, 'version' => $record->version],
        );
        if (0 === $affected) {
            throw new OrderModifiedConcurrently();
        }
        ++$record->version;
    }

    /**
     * Adds the entries of the history beyond the stored ones, in their positions.
     *
     * @return bool whether any was added
     */
    private static function appendHistory(Order $order, OrderRecord $record): bool
    {
        $history = $order->history();
        $stored = $record->statusChanges->count();
        for ($position = $stored; $position < \count($history); ++$position) {
            $change = $history[$position];
            $staff = $change->actor()->staffMember();
            $record->statusChanges->add(new OrderStatusChangeRecord(
                $record,
                $position,
                $change->from()?->value,
                $change->to()->value,
                $change->occurredAt(),
                $change->actor()->type()->value,
                $staff?->staffId(),
                $staff?->username(),
                $change->note(),
            ));
        }

        return \count($history) > $stored;
    }

    private static function toDomain(OrderRecord $record): Order
    {
        $currency = Currency::from($record->currency);
        $lines = [];
        foreach ($record->lines as $line) {
            // The stored values of the line, never computed anew (orders before discount codes keep theirs, D8).
            $lines[] = OrderLine::of(
                VariantId::fromString($line->variantId),
                ProductId::fromString($line->productId),
                $line->productName,
                $line->variantLabel,
                $line->quantity,
                PriceCopy::of($line->unitNet, $line->unitVat, $line->unitGross, $line->vatRateBp, $line->taxClass, $currency),
                LineAmounts::of($line->discountGross, $line->lineNet, $line->lineVat, $line->lineGross, $currency),
                match (true) {
                    null === $line->promotionId => null,
                    null !== $line->promotionAmountOff => PromotionCopy::amount($line->promotionId, $line->promotionName ?? '', $line->promotionAmountOff, $line->regularUnitGross ?? 0),
                    default => PromotionCopy::of($line->promotionId, $line->promotionName ?? '', $line->promotionPercentOff ?? 0, $line->regularUnitGross ?? 0),
                },
                $line->sku,
            );
        }

        return Order::reconstitute(
            id: OrderId::fromString($record->id),
            number: OrderNumber::fromString($record->number),
            owner: self::CUSTOMER === $record->ownerType ? OrderOwner::customer($record->customerId ?? '') : OrderOwner::guest(),
            accessToken: null === $record->accessToken ? null : AccessToken::fromString($record->accessToken),
            // As stored, without the rule of texts: an order stored before a stricter rule is still read and processed.
            contact: Contact::stored(EmailAddress::stored($record->email), $record->fullName, $record->phone),
            // CHAR(6) pads the empty code of an anonymized order (spec privacy, P1) with spaces.
            shippingAddress: null === $record->street ? null : ShippingAddress::stored($record->street, rtrim($record->postalCode ?? '', ' '), $record->city ?? ''),
            lines: $lines,
            discount: null === $record->discountCode ? null : OrderDiscount::of($record->discountCode, OrderDiscountKind::from($record->discountKind ?? ''), $record->discountValue ?? 0, Money::of($record->discountGross ?? 0, $currency)),
            delivery: self::delivery($record, $currency),
            status: OrderStatus::from($record->status),
            idempotencyKey: IdempotencyKey::fromString($record->idempotencyKey),
            requestFingerprint: RequestFingerprint::fromString($record->requestFingerprint),
            placedAt: $record->placedAt,
            paymentDeadline: $record->paymentDeadline,
            paidAt: $record->paidAt,
            paymentId: null === $record->paymentId ? null : PaymentId::fromString($record->paymentId),
            cancelledAt: $record->cancelledAt,
            cancellationReason: null === $record->cancellationReason ? null : CancellationReason::from($record->cancellationReason),
            shippedAt: $record->shippedAt,
            deliveredAt: $record->deliveredAt,
            returnedAt: $record->returnedAt,
            refund: self::refund($record, $currency),
            history: array_values(array_map(self::statusChange(...), $record->statusChanges->toArray())),
            version: $record->version,
            trackingNumber: null === $record->trackingNumber ? null : TrackingNumber::fromString($record->trackingNumber),
            billingDetails: null === $record->billingDetails ? null : BillingDetails::stored(...$record->billingDetails),
            pickupPoint: null === $record->pickupPoint ? null : OrderPickupPoint::of($record->pickupPoint['code'], $record->pickupPoint['name'], $record->pickupPoint['street'], $record->pickupPoint['postalCode'], $record->pickupPoint['city'], $record->pickupPoint['openingHours']),
            cartPromotion: null === $record->cartPromotionId ? null : CartPromotionCopy::of($record->cartPromotionId, $record->cartPromotionName ?? '', $record->cartPromotionKind ?? '', $record->cartPromotionValue, null === $record->cartPromotionGross ? null : Money::of($record->cartPromotionGross, $currency)),
            freeDelivery: null === $record->freeDeliveryPromotionId ? null : CartPromotionCopy::of($record->freeDeliveryPromotionId, $record->freeDeliveryPromotionName ?? '', 'free_delivery', null, null),
            returns: self::returns($record, $currency),
            detailsHistory: array_values(array_map(self::detailsChange(...), $record->detailsChanges->toArray())),
        );
    }

    private static function detailsChange(OrderDetailsChangeRecord $record): OrderDetailsChange
    {
        $changes = [];
        foreach ($record->changes as $change) {
            $changes[$change['field']] = [$change['before'], $change['after']];
        }
        \assert([] !== $changes);

        return new OrderDetailsChange($record->occurredAt, StaffActor::of($record->staffId, $record->staffUsername), $changes);
    }

    /**
     * @return list<OrderReturn> by sequence (a record from the identity map keeps the order it was added in)
     */
    private static function returns(OrderRecord $record, Currency $currency): array
    {
        $records = $record->returns->toArray();
        usort($records, static fn (OrderReturnRecord $left, OrderReturnRecord $right): int => $left->sequence <=> $right->sequence);

        return array_map(static fn (OrderReturnRecord $return): OrderReturn => self::orderReturn($return, $currency), $records);
    }

    private static function orderReturn(OrderReturnRecord $record, Currency $currency): OrderReturn
    {
        $completedBy = null === $record->refundCompletedByStaffId ? null : StaffActor::of($record->refundCompletedByStaffId, $record->refundCompletedByUsername ?? '');
        $restock = null === $record->restockedAt || null === $record->restockLines ? null : ReturnRestock::of(
            $record->restockedAt,
            StaffActor::of($record->restockedByStaffId ?? '', $record->restockedByUsername ?? ''),
            $record->restockNote,
            self::quantities($record->restockLines),
        );

        return OrderReturn::stored(
            OrderReturnId::fromString($record->id),
            $record->sequence,
            $record->registeredAt,
            StaffActor::of($record->staffId, $record->staffUsername),
            $record->note,
            self::quantities($record->lines),
            Refund::reconstitute(Money::of($record->refundAmount, $currency), $record->refundDueAt, $record->refundCompletedAt, $completedBy, $record->refundNote),
            $restock,
            $record->requestId,
        );
    }

    /**
     * The stored copy of the delivery, never computed anew; none for an order placed before the delivery (P17).
     */
    private static function delivery(OrderRecord $record, Currency $currency): ?OrderDelivery
    {
        if (null === $record->deliveryMethodId) {
            return null;
        }
        $shares = array_values(array_map(
            static fn (OrderDeliveryVatRecord $share): OrderDeliveryShare => OrderDeliveryShare::of($share->vatRateBp, $share->gross, $share->net, $share->vat, $currency),
            $record->deliveryShares->toArray(),
        ));

        return OrderDelivery::of($record->deliveryMethodId, $record->deliveryMethodName ?? '', $record->deliveryTrackingUrlTemplate, $record->deliveryGross, $shares, $currency);
    }

    private static function refund(OrderRecord $record, Currency $currency): ?Refund
    {
        if (null === $record->refundAmount || null === $record->refundDueAt) {
            return null;
        }
        $completedBy = null === $record->refundCompletedByStaffId ? null : StaffActor::of($record->refundCompletedByStaffId, $record->refundCompletedByUsername ?? '');

        return Refund::reconstitute(Money::of($record->refundAmount, $currency), $record->refundDueAt, $record->refundCompletedAt, $completedBy, $record->refundNote);
    }

    private static function statusChange(OrderStatusChangeRecord $record): OrderStatusChange
    {
        $actor = match (StatusActorType::from($record->actorType)) {
            StatusActorType::System => StatusActor::system(),
            StatusActorType::Customer => StatusActor::customer(),
            StatusActorType::Staff => StatusActor::staff(StaffActor::of($record->staffId ?? '', $record->staffUsername ?? '')),
        };

        return new OrderStatusChange(
            null === $record->fromStatus ? null : OrderStatus::from($record->fromStatus),
            OrderStatus::from($record->toStatus),
            $record->occurredAt,
            $actor,
            $record->note,
        );
    }
}
