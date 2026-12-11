<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

/**
 * A transfer with its note, version, the steps it made and its lines (by SKU).
 */
final readonly class StockTransferDetail
{
    /**
     * @param list<StockTransferLineView> $lines
     */
    public function __construct(
        public StockTransferSummary $summary,
        public ?string $note,
        public int $version,
        public ?StockTransferStepView $dispatched,
        public ?StockTransferStepView $received,
        public ?StockTransferStepView $cancelled,
        public array $lines,
    ) {
    }
}
