<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A return or complaint request of a customer (docs/features/post-sale/spec.md), written by
 * DoctrineReturnRequestRepository: added when submitted, changed once by the decision (optimistic locking). The foreign
 * keys to the order and to the return it made have no ON DELETE CASCADE: orders are kept for ever. The migration adds the
 * CHECK constraints: the sequence from 1, the kind, the reason and the status of their lists, the pieces a non-empty
 * JSON list, the decision (moment and staff member together, only once decided; the return only when accepted, the
 * reason of the rejection only when rejected).
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_return_request')]
#[ORM\UniqueConstraint(name: 'ordering_return_request_order_sequence_key', columns: ['order_id', 'sequence'])]
#[ORM\UniqueConstraint(name: 'ordering_return_request_order_key_key', columns: ['order_id', 'idempotency_key'])]
#[ORM\UniqueConstraint(name: 'ordering_return_request_return_id_key', columns: ['return_id'])]
// DBAL requires an index with exactly the foreign key column; the unique keys starting with it do not fulfil it.
#[ORM\Index(name: 'ordering_return_request_order_id_idx', columns: ['order_id'])]
// The queue of the panel (status=submitted, the oldest first) and the list of all (the newest first), keyset on (submitted_at, id).
#[ORM\Index(name: 'ordering_return_request_status_submitted_idx', columns: ['status', 'submitted_at', 'id'])]
#[ORM\Index(name: 'ordering_return_request_submitted_idx', columns: ['submitted_at', 'id'])]
// The requests of real orders whose description the retention of personal data still has to clear (DbalOrderPersonalData).
#[ORM\Index(name: 'ordering_return_request_retention_idx', columns: ['submitted_at', 'id'], options: ['where' => '((NOT demo) AND (description IS NOT NULL))'])]
class ReturnRequestRecord
{
    #[ORM\Column(length: 20)]
    public string $status = 'submitted';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $decidedByStaffId = null;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $decidedByUsername = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $rejectionReason = null;

    /** The return of the order the acceptance made. */
    #[ORM\ManyToOne(targetEntity: OrderReturnRecord::class)]
    #[ORM\JoinColumn(name: 'return_id', referencedColumnName: 'id', nullable: true)]
    public ?OrderReturnRecord $return = null;

    /** The description of a real request is cleared by the retention of personal data. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    /**
     * A request of the demo data, like OrderRecord::$demo: true only from the COPY of the generator or the UPDATE of the
     * demo traffic (DemoOrderFlag); the ORM writes false and never changes it later. No HTTP API sets, changes or shows it.
     */
    #[ORM\Column(options: ['default' => false])]
    public bool $demo = false;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $version = 1;

    /**
     * Only the id is readonly: a refresh under the lock writes every other field again (a JSONB value comes back with
     * its keys in the order of PostgreSQL), which a readonly property refuses.
     *
     * @param list<array{variantId: string, quantity: int}> $lines the requested pieces, in the order of the lines of the order
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
        #[ORM\ManyToOne(targetEntity: OrderRecord::class)]
        #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
        public OrderRecord $order,
        #[ORM\Column(type: Types::INTEGER)]
        public int $sequence,
        #[ORM\Column(length: 20)]
        public string $kind,
        #[ORM\Column(length: 30, nullable: true)]
        public ?string $reason,
        #[ORM\Column(type: Types::JSONB)]
        public array $lines,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $submittedAt,
        #[ORM\Column(length: 100)]
        public string $idempotencyKey,
        #[ORM\Column(length: 64)]
        public string $requestFingerprint,
    ) {
    }
}
