<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Invoicing\Domain\CorrectionKind;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;

/**
 * A document in the invoice list of the panel. The buyer is empty (and $buyerNip null) when the retention removed
 * the personal data.
 */
final readonly class BackofficeInvoiceListItem
{
    public function __construct(
        public string $invoiceId,
        public InvoiceKind $kind,
        public ?CorrectionKind $correctionKind,
        public string $number,
        public string $orderId,
        public string $orderNumber,
        public \DateTimeImmutable $issuedAt,
        public int $totalGross,
        public string $buyerName,
        public ?string $buyerNip,
        public bool $personalDataRemoved,
        public KsefStatus $ksefStatus,
    ) {
    }
}
