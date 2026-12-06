<?php

declare(strict_types=1);

namespace App\Ordering\Application\View;

/**
 * The goods of a returned order put back on the stock: when, by whom, the note and the pieces by variant id (only the
 * lines that took any).
 */
final readonly class ReturnRestockView
{
    /**
     * @param array<string, int> $quantities
     */
    public function __construct(
        public \DateTimeImmutable $restockedAt,
        public string $staffId,
        public string $staffUsername,
        public ?string $note,
        public array $quantities,
    ) {
    }
}
