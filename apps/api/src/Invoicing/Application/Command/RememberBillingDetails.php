<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Command;

/**
 * Remember the other billing details of a placed order as those of its customer (docs/features/invoicing/spec.md, F4).
 */
final readonly class RememberBillingDetails
{
    public function __construct(public string $orderId)
    {
    }
}
