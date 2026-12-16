<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

/**
 * A generated return of an order: a row of ordering_order_return with its refund (due 14 days after the return,
 * completed or not), its restock (the pieces fit for sale, none for a complaint; or not yet restocked) and the request
 * it came from, if any (docs/features/demo-data/spec.md, "Zgłoszenia i zwroty").
 */
final readonly class ReturnSpec
{
    /**
     * @param list<array{variantId: string, quantity: int}>      $lines        the returned pieces of the lines, in their positions, none of 0
     * @param list<array{variantId: string, quantity: int}>|null $restockLines the pieces put back on the stock, null before the restock
     */
    public function __construct(
        public string $id,
        public int $sequence,
        public \DateTimeImmutable $registeredAt,
        public string $staffId,
        public string $staffUsername,
        public array $lines,
        public bool $deliveryReturned,
        public int $refundAmount,
        public \DateTimeImmutable $refundDueAt,
        public ?\DateTimeImmutable $refundCompletedAt,
        public ?string $refundCompletedById,
        public ?string $refundCompletedByUsername,
        public ?\DateTimeImmutable $restockedAt,
        public ?string $restockedById,
        public ?string $restockedByUsername,
        public ?array $restockLines,
        public ?string $requestId,
    ) {
    }
}
