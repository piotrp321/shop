<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Address\ProductPublicId;
use App\Catalog\Application\Port\ProductPageOffers;
use App\Catalog\Application\Port\ProductPageReviewsSource;
use App\Catalog\Application\Query\GetProductByPublicId;
use App\Catalog\Application\Query\ProductDetails;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Everything the store page of a product reads, in one public, cacheable answer: the details, the offer and the first
 * page of the published reviews (docs/features/product-page/spec.md); the offer and the reviews come through the ports of
 * Catalog from the modules that own them. Each part is the body of its own endpoint
 * (`GET /api/v1/products/{publicId}`, `GET /api/v1/product-offers`, `GET /api/v1/products/{productId}/reviews`), so the
 * answer is stored under the tags of the three: a change of the price, the stock or the ratings of the product purges
 * the tag of the product, as it does for them, and the page is as fresh as it was with three reads.
 */
final class ProductViewController
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $queryBus,
        private readonly ProductPageOffers $offers,
        private readonly ProductPageReviewsSource $reviews,
        private readonly CacheTagger $cacheTagger,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/product-views/{publicId}', name: 'catalog_product_view', requirements: ['publicId' => ProductPublicId::PATTERN], methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(string $publicId): JsonResponse
    {
        $number = ProductPublicId::parse($publicId);
        /** @var ProductDetails|null $details */
        $details = null === $number ? null : $this->handle(new GetProductByPublicId($number));

        if (null === $details) {
            // As the details endpoint: built here, so that the 404 carries the cache headers and the tag of the page.
            $response = new JsonResponse(
                ['type' => 'about:blank', 'title' => Response::$statusTexts[Response::HTTP_NOT_FOUND], 'status' => Response::HTTP_NOT_FOUND, 'detail' => 'Produkt nie istnieje.'],
                Response::HTTP_NOT_FOUND,
            );
            $response->headers->set('Content-Type', 'application/problem+json');
            $response->setPublic();
            $response->setMaxAge(60);
            $this->cacheTagger->tag($response, null === $number ? [CacheTags::CATALOG] : [CacheTags::CATALOG, CacheTags::productPage($number)]);

            return $response;
        }

        $response = new JsonResponse([
            'details' => $details,
            'offer' => ProductPageJson::offer($this->offers->of($details->id)),
            'reviews' => ProductPageJson::reviews($this->reviews->firstPage($details->id)),
        ]);
        $response->setPublic();
        $response->setMaxAge(60);
        $response->setSharedMaxAge(3600);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG, CacheTags::product($details->id)]);

        return $response;
    }
}
