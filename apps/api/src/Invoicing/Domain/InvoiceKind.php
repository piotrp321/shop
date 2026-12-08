<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * An invoice (`VAT`) or a correction of one (`KOR`); the value is the prefix of the number of its series.
 */
enum InvoiceKind: string
{
    case Vat = 'VAT';
    case Correction = 'KOR';

    public function prefix(): string
    {
        return match ($this) {
            self::Vat => 'FV',
            self::Correction => 'KOR',
        };
    }
}
