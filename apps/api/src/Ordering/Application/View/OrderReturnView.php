<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * A return of an order as the panel shows it: its position, who registered it, when and with which note, the pieces
 * by variant id (only the lines that returned any), its refund, the goods put back on the stock (null while they wait
 * for it) and the request of the customer it accepted (null for a return of staff alone).
 */
final readonly class OrderReturnView
{
    /**
     * @param array<string, int> $quantities
     */
    public function __construct(
        public string $returnId,
        public int $sequence,
        public \DateTimeImmutable $registeredAt,
        public string $staffId,
        public string $staffUsername,
        public string $note,
        public array $quantities,
        public RefundView $refund,
        public ?ReturnRestockView $restock,
        public ?string $requestId,
    ) {
    }
}
