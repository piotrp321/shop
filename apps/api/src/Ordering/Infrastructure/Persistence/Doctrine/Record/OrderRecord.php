<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the Order aggregate; only DoctrineOrderRepository maps it to and from the domain. The number
 * and the Idempotency-Key are unique. The migration adds the CHECK constraints the mapping cannot express: a customer
 * id exactly for an order of a customer, an access token exactly for an order of a guest, total_net + total_vat =
 * total_gross, paid_at together with payment_id exactly for an order paid for (paid, shipped, delivered, returned,
 * cancelled by staff), cancelled_at and cancellation_reason exactly for a cancelled one, shipped_at exactly from
 * shipped on, delivered_at only for delivered and returned, returned_at exactly for returned, the refund of the
 * cancellation (amount and due date) exactly for a paid order cancelled by staff, its completion (moment, staff id and
 * name together, the note only with them) only with a refund, the summary of the pending refunds (sum and due date)
 * together and not negative, the copy of the discount code (code, kind, value, amount) together or not at all,
 * and (added NOT VALID, validated by a later migration, apps/api/CLAUDE.md) the delivery: the id and the name of the
 * method together, the tracking template only with a method, delivery_net + delivery_vat = delivery_gross (none
 * negative), a cost only with a method, and the tracking number only from the shipping on. The returns are rows of
 * ordering_order_return (OrderReturnRecord).
 * No foreign key to the tables of other modules: the order keeps copies
 * (payment_id too).
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order')]
#[ORM\UniqueConstraint(name: self::NUMBER_CONSTRAINT, columns: ['number'])]
#[ORM\UniqueConstraint(name: self::IDEMPOTENCY_KEY_CONSTRAINT, columns: ['idempotency_key'])]
// The list of the panel: the migration makes the first two descending (placed_at DESC, id DESC), which the mapping
// cannot express, and adds an index on lower(email) the mapping does not know (an expression, so the schema tools
// ignore it). The condition of the pending refunds is written as PostgreSQL returns it, so the mapped schema equals
// the migrated one.
#[ORM\Index(name: 'ordering_order_placed_at_id_idx', columns: ['placed_at', 'id'])]
#[ORM\Index(name: 'ordering_order_status_placed_at_id_idx', columns: ['status', 'placed_at', 'id'])]
// The history of a customer: (customer_id, placed_at DESC, id DESC) of the orders of customers only, written the same way.
#[ORM\Index(name: 'ordering_order_customer_placed_at_id_idx', columns: ['customer_id', 'placed_at', 'id'], options: ['where' => "((owner_type)::text = 'customer'::text)"])]
#[ORM\Index(name: 'ordering_order_pending_refund_due_idx', columns: ['pending_refund_due_at', 'id'], options: ['where' => '(pending_refund_due_at IS NOT NULL)'])]
// The export of the refunds to do by a key that does not change (placed_at DESC, id DESC; E4 of csv-transfer).
#[ORM\Index(name: 'ordering_order_pending_refund_placed_idx', columns: ['placed_at', 'id'], options: ['where' => '(pending_refund_due_at IS NOT NULL)'])]
// The sort by the amount: (total_gross, id) and (status, total_gross, id), created CONCURRENTLY by the migration, which
// the mapping cannot express.
#[ORM\Index(name: 'ordering_order_total_gross_id_idx', columns: ['total_gross', 'id'])]
// The filter by the payment state with either sort, of the orders not simply paid (Version20261214100100).
#[ORM\Index(name: 'ordering_order_payment_state_placed_idx', columns: ['payment_state', 'placed_at', 'id'], options: ['where' => "((payment_state)::text <> 'paid'::text)"])]
#[ORM\Index(name: 'ordering_order_payment_state_total_idx', columns: ['payment_state', 'total_gross', 'id'], options: ['where' => "((payment_state)::text <> 'paid'::text)"])]
#[ORM\Index(name: 'ordering_order_payment_state_status_placed_idx', columns: ['payment_state', 'status', 'placed_at', 'id'], options: ['where' => "((payment_state)::text <> 'paid'::text)"])]
#[ORM\Index(name: 'ordering_order_delivery_method_placed_idx', columns: ['delivery_method_id', 'placed_at', 'id'])]
#[ORM\Index(name: 'ordering_order_status_total_gross_id_idx', columns: ['status', 'total_gross', 'id'])]
// The rebuild of the hourly sales: the paid orders by the moment of their payment, created CONCURRENTLY by the migration.
#[ORM\Index(name: 'ordering_order_paid_at_idx', columns: ['paid_at'], options: ['where' => '(paid_at IS NOT NULL)'])]
// The rebuild of the refunds of the hourly sales: the completed refunds of cancellations, created CONCURRENTLY too.
#[ORM\Index(name: 'ordering_order_refund_completed_at_idx', columns: ['refund_completed_at'], options: ['where' => '(refund_completed_at IS NOT NULL)'])]
// The candidates of the retention of personal data: the real orders that still have them (docs/features/privacy/spec.md).
#[ORM\Index(name: 'ordering_order_retention_idx', columns: ['placed_at', 'id'], options: ['where' => "((NOT demo) AND ((email)::text <> ''::text))"])]
class OrderRecord
{
    public const string NUMBER_CONSTRAINT = 'ordering_order_number_key';
    public const string IDEMPOTENCY_KEY_CONSTRAINT = 'ordering_order_idempotency_key_key';

    #[ORM\Column(length: 20)]
    public string $number;

    #[ORM\Column(length: 20)]
    public string $status;

    #[ORM\Column(length: 16)]
    public string $ownerType;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $customerId = null;

    #[ORM\Column(length: 43, nullable: true)]
    public ?string $accessToken = null;

    #[ORM\Column(length: 254)]
    public string $email;

    /**
     * An order of the demo data (docs/features/demo-data/spec.md, "Flaga `demo`"): true only from the COPY of the generator
     * (OrdersLoader) or the UPDATE of the demo traffic (DemoOrderFlag); the ORM writes false and never changes it later.
     * No HTTP API sets, changes or shows it.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $demo = false;

    #[ORM\Column(length: 100)]
    public string $fullName;

    #[ORM\Column(length: 12)]
    public string $phone;

    /** The shipping address: null with a pickup point (the migration requires exactly one of the two). */
    #[ORM\Column(length: 100, nullable: true)]
    public ?string $street = null;

    #[ORM\Column(length: 6, nullable: true, options: ['fixed' => true])]
    public ?string $postalCode = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 2, options: ['fixed' => true])]
    public string $country;

    #[ORM\Column(length: 3, options: ['fixed' => true])]
    public string $currency;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalNet;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalVat;

    #[ORM\Column(type: Types::BIGINT)]
    public int $totalGross;

    /** The copy of the discount code: the migration requires the four columns together or none. */
    #[ORM\Column(length: 32, nullable: true)]
    public ?string $discountCode = null;

    #[ORM\Column(length: 8, nullable: true)]
    public ?string $discountKind = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $discountValue = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $discountGross = null;

    /**
     * The copy of the cart discount (R14): id, name, kind together; value and amount with a percent or an amount.
     */
    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $cartPromotionId = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $cartPromotionName = null;

    #[ORM\Column(length: 16, nullable: true)]
    public ?string $cartPromotionKind = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $cartPromotionValue = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $cartPromotionGross = null;

    /** The copy of the free delivery promotion: id and name together. */
    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $freeDeliveryPromotionId = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $freeDeliveryPromotionName = null;

    /**
     * The copy of the delivery method of the order (docs/features/delivery/spec.md, W11); none for an order placed
     * before the delivery (P17), whose delivery costs 0.
     */
    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $deliveryMethodId = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $deliveryMethodName = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $deliveryTrackingUrlTemplate = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $deliveryGross = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $deliveryNet = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $deliveryVat = 0;

    /**
     * The tracking number of the shipment (W8): written when staff ship the order and when they correct it, null
     * without one; the CHECK of the table allows it only from the shipment on.
     */
    #[ORM\Column(length: 40, nullable: true)]
    public ?string $trackingNumber = null;

    #[ORM\Column(length: 100)]
    public string $idempotencyKey;

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    public string $requestFingerprint;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $placedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $paymentDeadline;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $paymentId = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $cancellationReason = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $shippedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $returnedAt = null;

    /** In grosze, in the currency of the order. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $refundAmount = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $refundDueAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $refundCompletedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $refundCompletedByStaffId = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $refundCompletedByUsername = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $refundNote = null;

    /**
     * The summary of the refunds still to transfer (of the cancellation and of the returns): their sum and the nearest
     * due date, both null without one. Written with every save of the order, so the list of the refunds to do keeps
     * one row per order and its index (pending_refund_due_at, id).
     */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $pendingRefundAmount = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $pendingRefundDueAt = null;

    /**
     * Order::paymentState(), written with every save of the order (never read back into it): the filter of the list
     * by the payment state reads it on its partial indexes.
     */
    #[ORM\Column(length: 20)]
    public string $paymentState;

    /**
     * Other details for the invoice given at the placement (docs/features/invoicing/spec.md, D2), none without them;
     * the retention of personal data clears them.
     *
     * @var array{type: string, name: string, nip: ?string, street: string, postalCode: string, city: string}|null
     */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    public ?array $billingDetails = null;

    /**
     * The copy of the pickup point (docs/features/checkout-delivery/spec.md, D9), none for an order to an address.
     *
     * @var array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string}|null
     */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    public ?array $pickupPoint = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    /** @var Collection<int, OrderLineRecord> by position */
    #[ORM\OneToMany(targetEntity: OrderLineRecord::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $lines;

    /** @var Collection<int, OrderDeliveryVatRecord> the shares of the cost of the delivery by VAT rate, written with the order */
    #[ORM\OneToMany(targetEntity: OrderDeliveryVatRecord::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['vatRateBp' => 'DESC'])]
    public Collection $deliveryShares;

    /** @var Collection<int, OrderStatusChangeRecord> by position */
    #[ORM\OneToMany(targetEntity: OrderStatusChangeRecord::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $statusChanges;

    /** @var Collection<int, OrderDetailsChangeRecord> by position */
    #[ORM\OneToMany(targetEntity: OrderDetailsChangeRecord::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => 'ASC'])]
    public Collection $detailsChanges;

    /**
     * The returns change (the completion of the refund, the restock), so a refresh of the order (under its lock)
     * refreshes them too.
     *
     * @var Collection<int, OrderReturnRecord> by sequence
     */
    #[ORM\OneToMany(targetEntity: OrderReturnRecord::class, mappedBy: 'order', cascade: ['persist', 'refresh'])]
    #[ORM\OrderBy(['sequence' => 'ASC'])]
    public Collection $returns;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
        $this->lines = new ArrayCollection();
        $this->deliveryShares = new ArrayCollection();
        $this->statusChanges = new ArrayCollection();
        $this->detailsChanges = new ArrayCollection();
        $this->returns = new ArrayCollection();
    }
}
