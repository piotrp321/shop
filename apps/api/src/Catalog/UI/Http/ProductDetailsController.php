<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Address\ProductPublicId;
use App\Catalog\Application\Query\GetProductByPublicId;
use App\Catalog\Application\Query\ProductDetails;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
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
    #[OA\Get(
        operationId: 'getProduct',
        summary: 'Product details',
        description: 'The product page data: the category path from the root to the main category, all the images in position order, '
            .'the variant axes and the variants (label and values in the order of the axes) in position order. The price and the '
            .'availability are in the product offer. `slug` is worked out from the current name (the address of the store page is '
            .'`/p<publicId>-<slug>`). A number that names no published product (a draft, an unknown number, one above '
            .'9007199254740991) gives 404. The 200 may be kept by a shared cache for an hour and is tagged for purging; the 404 for '
            .'60 seconds, tagged for purging when the product is published.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', required: true, description: 'The public number of the product: digits without a leading zero, at most 9007199254740991.', schema: new OA\Schema(type: 'string', pattern: '^[1-9][0-9]{0,15}$')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The product.',
                content: new OA\JsonContent(ref: '#/components/schemas/ProductDetails'),
            ),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'No published product has the number (problem details).'),
            new ProblemResponse(503, 'A token was sent and the keys of its issuer cannot be fetched (problem details without technical details).'),
        ],
    )]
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
