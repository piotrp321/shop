<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\StaffActor;

/**
 * The goods of a return of an order received back on the stock (Inventory), in the transaction of the restock, after
 * the lock of the order and before its save.
 */
interface ReturnedStock
{
    /**
     * Receives every line or none into the chosen warehouse: a receipt of the staff member per variant, keyed by the
     * return and the variant, with a note naming the order and the return. Any failure of Inventory is thrown as it is.
     *
     * @param int                    $sequence    the position of the return in its order, from 1
     * @param string                 $warehouseId the warehouse of Inventory the goods come back into
     * @param list<ReturnedQuantity> $lines       each variant once, each with a quantity above 0; empty checks only the warehouse
     *
     * @throws ReturnedWarehouseMissing the warehouse does not exist; nothing is received
     * @throws ReturnedVariantMissing   a variant is no longer in the catalogue; nothing is received
     */
    public function receive(OrderReturnId $returnId, int $sequence, OrderNumber $number, string $warehouseId, array $lines, StaffActor $staff): void;
}
