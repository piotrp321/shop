<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One return of an order (docs/features/post-sale/spec.md, "Zwroty zamówienia"), written with the order by
 * DoctrineOrderRepository: the returned pieces, its refund and the goods put back on the stock. Rows are added in
 * their sequence and changed only by the completion of the refund and the restock. The foreign key to the order has
 * no ON DELETE CASCADE, like the lines: orders are kept for ever. The migration adds the CHECK constraints: the
 * sequence from 1, the pieces a non-empty JSON list, the refund not negative, its completion (moment, staff id and
 * name together, the note only with them), the restock (moment, staff member and lines together, the note only with
 * them).
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order_return')]
#[ORM\UniqueConstraint(name: 'ordering_order_return_order_sequence_key', columns: ['order_id', 'sequence'])]
#[ORM\UniqueConstraint(name: 'ordering_order_return_request_id_key', columns: ['request_id'])]
// DBAL requires an index with exactly the foreign key column; the unique (order_id, sequence) does not fulfil it.
#[ORM\Index(name: 'ordering_order_return_order_id_idx', columns: ['order_id'])]
// The rebuild of the refunds of the hourly sales by the moment of their completion.
#[ORM\Index(name: 'ordering_order_return_refund_completed_at_idx', columns: ['refund_completed_at'], options: ['where' => '(refund_completed_at IS NOT NULL)'])]
class OrderReturnRecord
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $refundCompletedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $refundCompletedByStaffId = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $refundCompletedByUsername = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $refundNote = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $restockedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $restockedByStaffId = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $restockedByUsername = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $restockNote = null;

    /**
     * The pieces put back of the lines that took any, in the order of the lines; empty when none was fit for sale.
     *
     * @var list<array{variantId: string, quantity: int}>|null
     */
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    public ?array $restockLines = null;

    /**
     * Only the id is readonly: a refresh under the lock writes every other field again (a JSONB value comes back with
     * its keys in the order of PostgreSQL), which a readonly property refuses.
     *
     * @param list<array{variantId: string, quantity: int}> $lines the returned pieces of the lines that returned any,
     *                                                             in the order of the lines
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
        #[ORM\ManyToOne(targetEntity: OrderRecord::class, inversedBy: 'returns')]
        #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
        public OrderRecord $order,
        #[ORM\Column(type: Types::INTEGER)]
        public int $sequence,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $registeredAt,
        #[ORM\Column(length: 255)]
        public string $staffId,
        #[ORM\Column(length: 255)]
        public string $staffUsername,
        #[ORM\Column(length: 500)]
        public string $note,
        #[ORM\Column(type: Types::JSONB)]
        public array $lines,
        /** In grosze, in the currency of the order. */
        #[ORM\Column(type: Types::BIGINT)]
        public int $refundAmount,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $refundDueAt,
        /** The request of the customer the return accepted (docs/features/post-sale/spec.md); none for staff alone. */
        #[ORM\Column(type: 'guid', nullable: true)]
        public ?string $requestId,
    ) {
    }
}
