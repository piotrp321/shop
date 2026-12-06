<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * A page of the refunds of payments (docs/features/payment/spec.md, „Zwroty płatności w panelu”): the pending ones by
 * the moment the refund became required, oldest first, the completed ones by the moment of completion, newest first.
 * $after is the nextCursor of the previous page of the same state.
 */
final readonly class ListPaymentRefunds
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE = 100;

    public function __construct(
        public PaymentRefundState $state,
        public ?string $after = null,
        public int $perPage = self::DEFAULT_PER_PAGE,
    ) {
        if ($perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw new \InvalidArgumentException(\sprintf('A page has 1 to %d refunds.', self::MAX_PER_PAGE));
        }
    }
}
