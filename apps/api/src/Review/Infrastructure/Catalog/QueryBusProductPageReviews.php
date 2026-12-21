<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Catalog;

use App\Catalog\Application\Port\ProductPageReviewsSource;
use App\Catalog\Application\ProductPage\ProductPageReview;
use App\Catalog\Application\ProductPage\ProductPageReviews;
use App\Review\Application\Port\PublishedReview;
use App\Review\Application\Query\GetProductReviews;
use App\Review\Application\View\ProductReviewsView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The first page of the reviews on the page of a product is Review's GetProductReviews on query.bus: the same read as
 * the endpoint of the reviews.
 */
final class QueryBusProductPageReviews implements ProductPageReviewsSource
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function firstPage(string $productId): ProductPageReviews
    {
        $view = $this->handle(new GetProductReviews($productId));
        \assert($view instanceof ProductReviewsView);

        return new ProductPageReviews(
            $view->summary->average,
            $view->summary->count,
            $view->summary->stars,
            array_map(static fn (PublishedReview $review): ProductPageReview => new ProductPageReview(
                $review->id,
                $review->authorName,
                $review->rating,
                $review->body,
                $review->publishedAt,
            ), $view->items),
            $view->nextPage,
        );
    }
}
