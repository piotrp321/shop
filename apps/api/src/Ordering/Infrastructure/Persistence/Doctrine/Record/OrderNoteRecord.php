<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An internal note of a staff member on an order (docs/features/admin-tools/spec.md, N3): outside the aggregate Order,
 * only added, never changed. The foreign key to the order has no ON DELETE CASCADE: orders are kept for ever. The
 * index (order_id, created_at, id) reads the timeline of an order in the order the notes were added and counts them.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order_note')]
#[ORM\Index(name: 'ordering_order_note_order_idx', columns: ['order_id', 'created_at', 'id'])]
class OrderNoteRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\ManyToOne(targetEntity: OrderRecord::class)]
        #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
        public readonly OrderRecord $order,
        #[ORM\Column(length: 2000)]
        public readonly string $text,
        #[ORM\Column(length: 255)]
        public readonly string $staffId,
        #[ORM\Column(length: 255)]
        public readonly string $staffUsername,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
