<?php

declare(strict_types=1);

namespace App\Payment\Application\Query;

/**
 * The two lists of the refunds of payments: those to do, oldest first, and those done, newest first.
 */
enum PaymentRefundState: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}
