<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Review\Application\Query\GetProductReviews;
use App\Review\Application\View\ProductReviewsView;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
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
    #[OA\Get(
        operationId: 'getProductReviews',
        summary: 'Published reviews of a product',
        description: 'The summary of the published ratings (count, average with one decimal, the number and share of each rating) and a page of '
            .'10 published reviews, the latest published first, up to page 100. A product without published reviews, also an unknown one, '
            .'has an empty summary and no items. The 200 may be kept by a shared cache for an hour and is tagged for purging.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'productId', in: 'path', required: true, description: 'Id of the product (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'page', in: 'query', required: false, description: 'Page number, 1 to 100.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: GetProductReviews::MAX_PAGE, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The reviews.', content: new OA\JsonContent(ref: '#/components/schemas/ProductReviews')),
            new ProblemResponse(400, 'The page is not a number from 1 to 100 (problem details with Polish `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'The id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::OPTIONAL_ISSUER_UNAVAILABLE),
        ],
    )]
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
