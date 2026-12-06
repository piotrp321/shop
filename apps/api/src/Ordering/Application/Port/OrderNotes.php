<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNote;

/**
 * The internal notes of orders, written in the transaction of AddOrderNote (docs/features/admin-tools/spec.md, N3,
 * N4): outside the aggregate Order, only added.
 */
interface OrderNotes
{
    /**
     * Serialises the writers of notes of the order until the end of the transaction, without touching the row of the
     * order (a change of its status does not wait for it).
     */
    public function lock(OrderId $orderId): void;

    /**
     * The notes the order has, as committed (under the lock, the ones of every earlier writer).
     */
    public function count(OrderId $orderId): int;

    public function add(OrderNote $note): void;
}
