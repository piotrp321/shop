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
     * The order of a document, read without loading the document: a document loaded before the lock of its order would
     * be the one its order's documents give under the lock, with a version older than the stored one.
     */
    public function orderOf(InvoiceId $id): ?string;

    /**
     * A document as stored, for showing it (its PDF, its email, a list), read without a lock: never the ground of a
     * decision, which reads the documents of the order under its lock (ofOrder).
     */
    public function forDisplay(InvoiceId $id): ?Invoice;

    /**
     * The documents of an order of the customer, oldest first, for showing them, read without a lock; none for an
     * order of a guest or of another customer.
     *
     * @return list<Invoice>
     */
    public function forCustomerOrder(string $customerId, string $orderId): array;

    /**
     * Stores what changes on a stored document: its version (a correction of it) and, later, its state in KSeF.
     * Called under the lock of its order.
     */
    public function save(Invoice $invoice): void;

    /**
     * The documents of an order, oldest first, as stored, locked to the end of the transaction. Called under the lock of
     * the order.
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
