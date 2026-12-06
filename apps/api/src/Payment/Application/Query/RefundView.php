<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * The refund a payment needs: why (a value of RefundReason), since when, and its completion, if done.
 */
final readonly class RefundView
{
    public function __construct(
        public string $reason,
        public \DateTimeImmutable $requiredAt,
        public ?RefundCompletionView $completion,
    ) {
    }
}
