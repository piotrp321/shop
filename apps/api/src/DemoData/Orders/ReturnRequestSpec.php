<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

/**
 * A generated return or complaint request: a row of ordering_return_request (docs/features/post-sale/spec.md, "Generator
 * danych demo"). An accepted one points at the return of its order; a rejected one has its reason and its staff member.
 */
final readonly class ReturnRequestSpec
{
    /**
     * @param 'withdrawal'|'complaint'                      $kind
     * @param 'submitted'|'accepted'|'rejected'             $status
     * @param list<array{variantId: string, quantity: int}> $lines
     */
    public function __construct(
        public string $id,
        public string $kind,
        public ?string $reason,
        public ?string $description,
        public array $lines,
        public \DateTimeImmutable $submittedAt,
        public string $idempotencyKey,
        public string $status,
        public ?\DateTimeImmutable $decidedAt,
        public ?string $decidedById,
        public ?string $decidedByUsername,
        public ?string $rejectionReason,
        public ?string $returnId,
    ) {
    }
}
