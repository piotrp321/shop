<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderReturnId;

/**
 * The sales read models (docs/features/sales-reports/spec.md): every hour (in UTC, so a whole hour of the Polish clock
 * too) with the orders paid in it and the refunds completed in it, and every product per day of the Polish calendar.
 * The pre-aggregation the dashboard and the report sum, never the orders themselves.
 */
interface SalesHours
{
    /**
     * Adds a paid order, as it is stored (its payment saved before), to the hour and the products of the day of its
     * payment, in the transaction of the caller (MarkOrderPaid): a rolled-back payment rolls the addition back with it.
     */
    public function add(OrderId $orderId): void;

    /**
     * Adds a completed refund, as it is stored (its completion saved before), to the hour of its completion, in the
     * transaction of the caller (CompleteRefund): the one of the return, or without it the one of the cancellation.
     */
    public function addRefund(OrderId $orderId, ?OrderReturnId $returnId): void;

    /**
     * The orders paid from $from (inclusive) to $to (exclusive), both the start of an hour.
     */
    public function totals(\DateTimeImmutable $from, \DateTimeImmutable $to): SalesTotals;
}
