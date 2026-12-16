<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One entry of the history of the details of an order (docs/features/order-edit/spec.md, E6), in its position (0 is
 * the first correction). Rows are only added; the only change is the retention of personal data, which leaves the
 * fields without their values (DbalOrderPersonalData, E7). The changes are a list of {field, before, after}.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ordering_order_details_change')]
// DBAL requires an index with exactly the foreign key column, as for ordering_order_status_change.
#[ORM\Index(name: 'ordering_order_details_change_order_id_idx', columns: ['order_id'])]
class OrderDetailsChangeRecord
{
    /**
     * @param list<array{field: string, before: ?string, after: ?string}> $changes
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: OrderRecord::class, inversedBy: 'detailsChanges')]
        #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
        public readonly OrderRecord $order,
        #[ORM\Id]
        #[ORM\Column(type: Types::INTEGER)]
        public readonly int $position,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $occurredAt,
        #[ORM\Column(length: 255)]
        public readonly string $staffId,
        #[ORM\Column(length: 255)]
        public readonly string $staffUsername,
        #[ORM\Column(type: Types::JSONB)]
        public readonly array $changes,
    ) {
    }
}
