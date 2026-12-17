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

    /**
     * The buyer a new correction of the current invoice goes to: the one of its last correction of the buyer's data,
     * else its own; none without a current invoice.
     */
    public function currentBuyer(): ?Buyer
    {
        $current = $this->current();

        return null === $current ? null : $this->buyerOf($current);
    }

    /**
     * The buyer of an invoice with its corrections of the buyer's data: the one of the last of them, else its own.
     */
    public function buyerOf(Invoice $invoice): Buyer
    {
        $buyer = $invoice->buyer();
        foreach ($this->documents as $document) {
            if (CorrectionKind::Buyer === $document->correctionKind() && null !== $document->correctedInvoiceId() && $document->correctedInvoiceId()->equals($invoice->id())) {
                $buyer = $document->buyer();
            }
        }

        return $buyer;
    }

    public function hasReturnCorrection(): bool
    {
        return [] !== $this->returnCorrections();
    }

    /**
     * The corrections of the returns, oldest first: the n-th corrects the n-th return of the order, because the
     * returns are corrected one by one in their order under the lock of the order.
     *
     * @return list<Invoice>
     */
    public function returnCorrections(): array
    {
        return array_values(array_filter($this->documents, static fn (Invoice $document): bool => CorrectionKind::Return === $document->correctionKind()));
    }

    /**
     * The invoice whose buyer is corrected: the current one, at the version the staff member saw, with its data
     * present, and a buyer other than its current one (the last correction of its data, else its own); another
     * taxpayer only for an order without a return.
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
        if ($buyer->equals($this->currentBuyer() ?? $current->buyer())) {
            throw BuyerNotCorrectable::unchanged();
        }

        return $current;
    }
}
