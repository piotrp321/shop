<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\ProductPage\ProductPageOffer;

/**
 * The offer of a published product for its page, with the Omnibus prices of the promotions. Catalog never decides what
 * can be bought or what the "from" price is: the adapter asks the module that owns the offer.
 */
interface ProductPageOffers
{
    /**
     * @param string $productId product UUID of a published product
     *
     * @throws \LogicException when the product has no offer (a published product always has one)
     */
    public function of(string $productId): ProductPageOffer;
}
