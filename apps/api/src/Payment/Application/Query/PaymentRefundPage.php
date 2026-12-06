<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

use App\Shared\Domain\BoundedCount;

/**
 * A page of the refunds of payments. $total counts the whole list (up to 10 000) on the first page only, null on the
 * next ones.
 */
final readonly class PaymentRefundPage
{
    /**
     * @param list<PaymentRefundView> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?BoundedCount $total,
    ) {
    }
}
