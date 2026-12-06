<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * Who marked the refund of a payment as done, when, and with what note.
 */
final readonly class RefundCompletionView
{
    public function __construct(
        public \DateTimeImmutable $completedAt,
        public string $staffUsername,
        public ?string $note,
    ) {
    }
}
