<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * What a correction corrects (D7): the returned goods, the data of the buyer, or everything down to zero before a new
 * invoice to another NIP.
 */
enum CorrectionKind: string
{
    case Return = 'return';
    case Buyer = 'buyer';
    case Zero = 'zero';
}
