<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\ProductPage\ProductPageReviews;

/**
 * The first page of the published reviews of a product for its page. Catalog never computes the ratings: the adapter
 * asks the module of the reviews.
 */
interface ProductPageReviewsSource
{
    /**
     * @param string $productId product UUID
     */
    public function firstPage(string $productId): ProductPageReviews;
}
