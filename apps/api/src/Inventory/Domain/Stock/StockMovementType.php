<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

enum StockMovementType: string
{
    case Receipt = 'receipt';
    case Correction = 'correction';
    case Reservation = 'reservation';
    case Release = 'release';
    case Commit = 'commit';
    /** Units leaving a warehouse with a stock transfer. */
    case TransferOut = 'transfer_out';
    /** Units coming into a warehouse with a stock transfer (the destination, or the source back when it is cancelled). */
    case TransferIn = 'transfer_in';
}
