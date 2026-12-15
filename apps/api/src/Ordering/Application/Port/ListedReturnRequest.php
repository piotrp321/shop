<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * A request as a row of the list of the panel.
 */
final readonly class ListedReturnRequest
{
    public function __construct(
        public string $id,
        public string $orderId,
        public string $orderNumber,
        public int $sequence,
        public string $kind,
        public ?string $reason,
        public string $status,
        public \DateTimeImmutable $submittedAt,
        /** The requested pieces of all its lines. */
        public int $pieces,
        /** When the request was decided, null while it waits. */
        public ?\DateTimeImmutable $decidedAt = null,
        /** The buyer as the order has them (removed data stays as it was replaced). */
        public string $customerName = '',
        public string $customerEmail = '',
        /** The first line requested: its variant and the name of the product as ordered. */
        public string $firstVariantId = '',
        public string $firstProductName = '',
        /** How many lines of the order the request names. */
        public int $lines = 1,
        /** The refund of the return registered on acceptance, in grosze; null while there is none. */
        public ?int $refundAmount = null,
        public string $currency = 'PLN',
    ) {
    }
}
