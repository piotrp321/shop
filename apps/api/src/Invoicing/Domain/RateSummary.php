<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The sum of a document at one rate: the gross of its lines, split into net and VAT by Pricing (D6).
 */
final readonly class RateSummary
{
    /**
     * @throws InvalidInvoice when net and VAT do not add up to the gross
     */
    public function __construct(public int $rateBp, public int $gross, public int $net, public int $vat)
    {
        if ($net + $vat !== $gross) {
            throw new InvalidInvoice('Net and VAT of a rate add up to its gross.');
        }
    }
}
