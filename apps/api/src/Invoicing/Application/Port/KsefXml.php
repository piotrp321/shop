<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Port;

use App\Invoicing\Domain\Invoice;

/**
 * The XML FA(3) of a document (docs/features/invoicing/spec.md, D9), made on demand from its copy and checked with the
 * official schema.
 */
interface KsefXml
{
    /**
     * @param Invoice|null $corrected the invoice a correction corrects; null for an invoice
     *
     * @throws InvalidKsefXml when the XML breaks the schema, a fault of the mapping and not of the document
     */
    public function of(Invoice $document, ?Invoice $corrected): string;
}
