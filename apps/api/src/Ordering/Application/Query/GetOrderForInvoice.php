<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * What Invoicing copies of an order onto its documents (docs/features/invoicing/spec.md, "Ordering"): null for an
 * unknown order. Invoicing asks for it under its lock of the order, so the answer is the order as committed then.
 */
final readonly class GetOrderForInvoice
{
    public function __construct(public string $orderId)
    {
    }
}
