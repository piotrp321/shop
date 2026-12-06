<?php

declare(strict_types=1);

namespace App\Payment\Domain;

/**
 * A refund of a payment a staff member transferred outside the shop: when, who (the `sub` of the token and the name of
 * the account) and an optional note (RefundNote).
 */
final readonly class RefundCompletion
{
    public function __construct(
        public \DateTimeImmutable $completedAt,
        public string $staffId,
        public string $staffUsername,
        public ?string $note,
    ) {
    }
}
