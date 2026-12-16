<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Port\PickedQuantity;
use App\Ordering\Domain\StaffTransition;

/**
 * A staff member changes the status of an order they saw at expectedVersion, with an optional note (required to
 * cancel and to register a return) and, for a shipment, an optional tracking number as staff typed it (the other
 * transitions take none) and the picking plan of the shipment (docs/features/warehouses/spec.md, R6; the other
 * transitions take none) and, for a return, the returned pieces (null for the whole order, F8 of
 * docs/features/invoicing/spec.md). The staff member is the `sub` and the name of the token of the `backoffice` realm.
 */
final readonly class ChangeOrderStatus
{
    /**
     * @param list<PickedQuantity>  $picking
     * @param list<ReturnLine>|null $returnLines
     */
    public function __construct(
        public string $orderId,
        public StaffTransition $transition,
        public int $expectedVersion,
        public ?string $note,
        public string $staffId,
        public string $staffUsername,
        public ?string $trackingNumber = null,
        public array $picking = [],
        public ?array $returnLines = null,
        // The permission the transition was granted by, for the audit trail; null outside a request of the panel.
        public ?string $permission = null,
    ) {
    }
}
