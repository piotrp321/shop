<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Query\GetProductReviews;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/products/{productId}/reviews. The violation messages never contain the submitted value.
 */
final class ProductReviewsQuery
{
    // Set after the constructor, as ListProductsQuery::$page: a value that is no int is a type error at the field.
    #[Assert\Range(notInRangeMessage: 'Numer strony musi być liczbą od 1 do 100.', min: 1, max: GetProductReviews::MAX_PAGE)]
    public int $page = 1;
}
