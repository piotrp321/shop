<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The documents of one order, read under its lock (docs/features/invoicing/spec.md, "Reguły dokumentów zamówienia").
 * The current invoice is the invoice no correction to zero replaced; an order has at most one.
 */
final readonly class OrderDocuments
{
    /**
     * @param list<Invoice> $documents oldest first
     */
    public function __construct(private array $documents)
    {
    }

    public function current(): ?Invoice
    {
        $zeroed = [];
        foreach ($this->documents as $document) {
            if (CorrectionKind::Zero === $document->correctionKind() && null !== $document->correctedInvoiceId()) {
                $zeroed[$document->correctedInvoiceId()->toString()] = true;
            }
        }
        foreach ($this->documents as $document) {
            if (InvoiceKind::Vat === $document->kind() && !isset($zeroed[$document->id()->toString()])) {
                return $document;
            }
        }

        return null;
    }

    public function hasReturnCorrection(): bool
    {
        foreach ($this->documents as $document) {
            if (CorrectionKind::Return === $document->correctionKind()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invoice whose buyer is corrected: the current one, at the version the staff member saw, with its data
     * present; another taxpayer only for an order without a return.
     *
     * @throws InvoiceNotCurrent
     * @throws InvoiceModifiedConcurrently
     * @throws BuyerNotCorrectable
     */
    public function forBuyerCorrection(InvoiceId $invoiceId, int $expectedVersion, Buyer $buyer, bool $orderReturned): Invoice
    {
        $current = $this->current();
        if (null === $current || !$current->id()->equals($invoiceId)) {
            throw new InvoiceNotCurrent();
        }
        if ($current->version() !== $expectedVersion) {
            throw new InvoiceModifiedConcurrently();
        }
        if ($current->personalDataRemoved()) {
            throw BuyerNotCorrectable::personalDataRemoved();
        }
        if (!$current->isTaxpayer($buyer) && ($orderReturned || $this->hasReturnCorrection())) {
            throw BuyerNotCorrectable::nipAfterReturn();
        }

        return $current;
    }
}
