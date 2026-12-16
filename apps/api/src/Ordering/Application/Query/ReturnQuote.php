<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The refund of a return, in minor units of its currency, its due date if the return were registered now, and whether
 * the customer gets an email about the return (SendReturnReceived: unless the contact is anonymized).
 */
final readonly class ReturnQuote
{
    public function __construct(
        public int $amount,
        public string $currency,
        public \DateTimeImmutable $dueAt,
        public bool $customerNotified,
    ) {
    }
}
