<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

/**
 * The queues of the orders of the dashboard, from the module that owns the orders.
 */
interface OrderQueues
{
    /**
     * Only the queues asked for are counted; the others are null.
     *
     * @param bool $refunds        the pending and the overdue refunds
     * @param bool $returnRequests the requests waiting for a decision and the complaints among them past the term of the answer
     */
    public function counts(bool $paidToShip, bool $awaitingPayment, bool $refunds, bool $returnRequests = false): OrderQueueCounts;
}
