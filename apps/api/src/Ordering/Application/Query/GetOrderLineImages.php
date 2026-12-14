<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The images of the products of the lines of an order, as Catalog has them now (the detail of the panel).
 */
final readonly class GetOrderLineImages
{
    /**
     * @param list<string> $variantIds the variants of the lines, at most Order::MAX_LINES
     */
    public function __construct(public array $variantIds)
    {
    }
}
