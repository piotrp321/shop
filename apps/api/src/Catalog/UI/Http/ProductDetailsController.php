<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Address\ProductPublicId;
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

final class ProductDetailsController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/products/{publicId}', name: 'catalog_product_details', requirements: ['publicId' => ProductPublicId::PATTERN], methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(string $publicId): JsonResponse
    {
        $number = ProductPublicId::parse($publicId);
        /** @var ProductDetails|null $details */
        $details = null === $number ? null : $this->handle(new GetProductByPublicId($number));

        if (null === $details) {
            // Built here, not thrown, so the answer carries the cache headers: a missing product is cached by Varnish
            // for 60 seconds under the `catalog` tag and, for a number that a product can have, the tag of its page,
            // so the publication of the product drops it (decision A4).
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

        $response = new JsonResponse($details);
        $response->setPublic();
        $response->setMaxAge(60);
        $response->setSharedMaxAge(3600);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG, CacheTags::product($details->id)]);

        return $response;
    }
}
