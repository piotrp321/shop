<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

interface InvoiceRepository
{
    /**
     * Stores a new document. A second document with its number fails on the unique index (a bug: the number is taken
     * under the lock of its series).
     */
    public function add(Invoice $invoice): void;

    /**
     * The documents of an order, oldest first.
     *
     * @return list<Invoice>
     */
    public function ofOrder(string $orderId): array;

    /**
     * The next sequence of the series: the largest stored one plus one, 1 for a new series. Called under the lock of
     * the series, in the transaction that stores the document, so a rolled back document leaves no gap (D4).
     */
    public function nextSequence(string $series): int;
}
