<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

use App\Invoicing\Application\Port\InvoiceLocks;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceRepository;
use Symfony\Component\Uid\Uuid;

/**
 * A document of a message of KSeF with the other documents of its order, under the lock of the order and read anew
 * (docs/features/invoicing/spec.md, "Blokady"): two messages about the same documents change them one after another.
 */
final readonly class KsefDocument
{
    /**
     * @param list<Invoice> $documents
     */
    private function __construct(public Invoice $document, public array $documents)
    {
    }

    /**
     * Null for an unknown document, which a message leaves alone.
     */
    public static function lock(string $invoiceId, InvoiceRepository $invoices, InvoiceLocks $locks): ?self
    {
        if (!Uuid::isValid($invoiceId)) {
            return null;
        }
        $id = InvoiceId::fromString(Uuid::fromString($invoiceId)->toRfc4122());
        $orderId = $invoices->orderOf($id);
        if (null === $orderId) {
            return null;
        }
        $locks->lockOrder($orderId);
        $documents = $invoices->ofOrder($orderId);
        foreach ($documents as $document) {
            if ($document->id()->equals($id)) {
                return new self($document, $documents);
            }
        }

        return null;
    }

    /**
     * The invoice a correction corrects; null for an invoice.
     */
    public function corrected(): ?Invoice
    {
        $id = $this->document->correctedInvoiceId();
        foreach ($this->documents as $document) {
            if (null !== $id && $document->id()->equals($id)) {
                return $document;
            }
        }

        return null;
    }
}
