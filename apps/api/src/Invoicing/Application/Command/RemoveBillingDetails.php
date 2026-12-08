<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Remove the remembered billing details of a customer from the account (docs/features/invoicing/spec.md, F4).
 */
final readonly class RemoveBillingDetails
{
    public function __construct(public string $customerId)
    {
    }
}
