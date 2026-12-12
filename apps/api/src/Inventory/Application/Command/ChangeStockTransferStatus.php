<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Domain\Transfer\TransferTransition;

/**
 * Dispatches, receives or cancels a transfer, based on the version of the view (docs/features/stock-transfers/spec.md,
 * A4).
 */
final readonly class ChangeStockTransferStatus
{
    /**
     * @param string $actorId   the `sub` of the backoffice token
     * @param string $actorName the name of the staff member from the token
     */
    public function __construct(
        public string $transferId,
        public TransferTransition $transition,
        public int $expectedVersion,
        public string $actorId,
        public string $actorName,
    ) {
    }
}
