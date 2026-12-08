<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

/**
 * The orders of the invoice list of the panel (docs/features/invoicing/spec.md, F14). The value is the key of the
 * `sort` parameter (a leading `-` is the descending direction) and the sort of a keyset cursor; the id always breaks
 * the ties, in the same direction.
 */
enum BackofficeInvoiceSort: string
{
    case IssuedDescending = '-issuedAt';
    case IssuedAscending = 'issuedAt';
    case TotalDescending = '-total';
    case TotalAscending = 'total';

    public function isDescending(): bool
    {
        return self::IssuedDescending === $this || self::TotalDescending === $this;
    }

    public function byTotal(): bool
    {
        return self::TotalDescending === $this || self::TotalAscending === $this;
    }
}
