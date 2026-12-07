<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\KsefTransitionNotAllowed;

/**
 * The official confirmation of receipt (UPO) of a document accepted in KSeF, simulated and marked as demo, made on
 * demand from the document and its state in KSeF (docs/features/invoicing/spec.md, "KSeF", "Pliki").
 */
interface KsefUpo
{
    /**
     * @param Invoice|null $corrected the invoice a correction corrects; null for an invoice
     *
     * @throws KsefTransitionNotAllowed when the document is not accepted in KSeF
     */
    public function of(Invoice $document, ?Invoice $corrected): string;
}
