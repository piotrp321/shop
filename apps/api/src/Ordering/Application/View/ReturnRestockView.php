<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The goods of a return of an order put back on the stock: the return (its id and position), when, by whom, the note
 * and the pieces by variant id (only the lines that took any).
 */
final readonly class ReturnRestockView
{
    /**
     * @param array<string, int> $quantities
     */
    public function __construct(
        public string $returnId,
        public int $returnSequence,
        public \DateTimeImmutable $restockedAt,
        public string $staffId,
        public string $staffUsername,
        public ?string $note,
        public array $quantities,
    ) {
    }
}
