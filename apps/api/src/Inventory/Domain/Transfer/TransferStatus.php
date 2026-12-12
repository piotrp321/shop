<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

/**
 * created → in_transit → received; created | in_transit → cancelled (docs/features/stock-transfers/spec.md, T2).
 */
enum TransferStatus: string
{
    case Created = 'created';
    case InTransit = 'in_transit';
    case Received = 'received';
    case Cancelled = 'cancelled';
}
