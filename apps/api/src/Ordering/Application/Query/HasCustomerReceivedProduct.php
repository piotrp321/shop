<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * Whether the customer has an order in which the product was delivered (the right to review it,
 * docs/features/reviews/spec.md, D3). Answers a bool.
 */
final readonly class HasCustomerReceivedProduct
{
    /**
     * @param string $customerId the `sub` of the token of the customer
     * @param string $productId  a UUID
     */
    public function __construct(public string $customerId, public string $productId)
    {
    }
}
