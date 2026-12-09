<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Price;

enum PriceChangeSource: string
{
    /** A staff member in the panel. */
    case Staff = 'staff';
    /** The demo data (`pricing:seed-demo`). */
    case Seed = 'seed';
    /** The repricing after a change of the tax class. */
    case TaxReconciliation = 'tax_reconciliation';
}
