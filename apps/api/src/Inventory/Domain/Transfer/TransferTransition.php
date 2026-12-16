<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

enum TransferTransition: string
{
    /** The units leave the source warehouse. */
    case Dispatch = 'dispatch';
    /** The units come into the destination warehouse. */
    case Receive = 'receive';
    /** Before the dispatch nothing changes; in transit the units come back into the source warehouse. */
    case Cancel = 'cancel';
}
