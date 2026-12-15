<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

final readonly class BackofficeReturnRequestListItem
{
    public function __construct(
        public string $id,
        public string $number,
        public string $orderId,
        public string $orderNumber,
        public string $kind,
        public ?string $reason,
        public int $pieces,
        public \DateTimeImmutable $submittedAt,
        public string $status,
        public ?\DateTimeImmutable $decidedAt,
        public string $customerName,
        public string $customerEmail,
        public string $firstVariantId,
        public string $firstProductName,
        public int $lines,
        public ?int $refundAmount,
        public string $currency,
        /** The last day to answer a complaint (ComplaintAnswerDeadline); null for a withdrawal. */
        public ?\DateTimeImmutable $answerDueOn,
        /** A complaint waiting past the term of its answer at the moment of the list. */
        public bool $answerOverdue,
    ) {
    }
}
