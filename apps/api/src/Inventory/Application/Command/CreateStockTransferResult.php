<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

final readonly class CreateStockTransferResult
{
    /**
     * @param bool $repeated whether the key belonged to a transfer created before
     */
    public function __construct(
        public string $transferId,
        public bool $repeated,
    ) {
    }
}
