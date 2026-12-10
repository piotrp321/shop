<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * A return of an order as Invoicing corrects it: the returned pieces and their gross of each line of the order (zero
 * for a line not in this return), whether the delivery came back with it (with the return that completes the order),
 * and its refund, which is the returned gross of the lines plus the delivery when it came back.
 */
final readonly class OrderForInvoiceReturn
{
    /**
     * @param list<OrderForInvoiceReturnLine> $lines one per line of the order, in the order of the order
     */
    public function __construct(
        public string $returnId,
        public int $sequence,
        public array $lines,
        public bool $deliveryReturned,
        public int $refundGross,
    ) {
    }
}
