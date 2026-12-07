<?php

declare(strict_types=1);

namespace App\Invoicing\Application;

use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceRepository;

/**
 * Reads a document with the invoice it corrects, for showing it; never under a lock and never for a decision.
 */
final readonly class InvoiceDocuments
{
    public function __construct(private InvoiceRepository $invoices)
    {
    }

    public function of(InvoiceId $id): ?InvoiceDocument
    {
        $invoice = $this->invoices->forDisplay($id);
        if (null === $invoice) {
            return null;
        }
        $correctedId = $invoice->correctedInvoiceId();

        return new InvoiceDocument($invoice, null === $correctedId ? null : $this->invoices->forDisplay($correctedId));
    }

    /**
     * The documents of an order of the customer, oldest first; an order of a guest, of another customer or without
     * documents gives none (F13).
     *
     * @return list<Invoice>
     */
    public function ofCustomerOrder(string $customerId, string $orderId): array
    {
        return $this->invoices->forCustomerOrder($customerId, $orderId);
    }

    /**
     * The document when it belongs to an order of the customer; another customer's document and an unknown one are
     * both null (F13).
     */
    public function ofCustomer(InvoiceId $id, string $customerId): ?InvoiceDocument
    {
        $document = $this->of($id);

        return null !== $document && $document->invoice->order()->customerId === $customerId ? $document : null;
    }
}
