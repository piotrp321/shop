<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

/**
 * The remembered billing details of a customer (docs/features/invoicing/spec.md, F4).
 */
final readonly class GetBillingDetails
{
    public function __construct(public string $customerId)
    {
    }
}
