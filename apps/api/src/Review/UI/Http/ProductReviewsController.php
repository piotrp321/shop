<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Query\GetProductReviews;
use App\Review\Application\View\ProductReviewsView;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The published reviews of a product for the store (docs/features/reviews/spec.md), a public read cached by Varnish
 * under the tag of the product, which a change of its published ratings purges.
 */
final class ProductReviewsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/products/{productId}/reviews', name: 'review_product_reviews', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(string $productId, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ProductReviewsQuery $query = new ProductReviewsQuery()): JsonResponse
    {
        $view = $this->handle(new GetProductReviews($productId, $query->page));
        \assert($view instanceof ProductReviewsView);

        $response = new JsonResponse(ReviewJson::productReviews($view));
        $response->setPublic();
        $response->setMaxAge(60);
        $response->setSharedMaxAge(3600);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG, CacheTags::product(strtolower($productId))]);

        return $response;
    }
}
