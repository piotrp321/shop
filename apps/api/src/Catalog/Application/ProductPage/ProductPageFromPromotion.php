<?php

declare(strict_types=1);

namespace App\Catalog\Application\ProductPage;

/**
 * The promotion of the variant that gives the "from" price: its Omnibus price in grosze (null when the variant had no
 * price before the start).
 */
final readonly class ProductPageFromPromotion
{
    public function __construct(public ?int $lowestPriorGross)
    {
    }
}
