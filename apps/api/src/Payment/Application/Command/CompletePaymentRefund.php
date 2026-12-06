<?php

declare(strict_types=1);

namespace App\Payment\Application\Command;

/**
 * A staff member marks the refund of a payment as done outside the shop (docs/features/payment/spec.md, „Zwroty
 * płatności w panelu”), with an optional note. $staffId is the `sub` of the backoffice token.
 */
final readonly class CompletePaymentRefund
{
    public function __construct(
        public string $paymentId,
        public ?string $note,
        public string $staffId,
        public string $staffUsername,
    ) {
    }
}
