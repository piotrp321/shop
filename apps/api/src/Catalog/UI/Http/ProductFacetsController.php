<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetProductFacets;
use App\Catalog\Application\Query\ProductFacets;
use App\Catalog\Application\Query\ProductListUnavailable;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The facets of a store listing in a request of their own (docs/features/search-completeness/spec.md, D1): the store
 * reads them beside the page, and Varnish keeps them under an address without the page and the sort.
 */
final class ProductFacetsController
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $queryBus,
        private readonly CacheTagger $cacheTagger,
        private readonly ValidatorInterface $validator,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/product-facets', name: 'catalog_product_facets', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    #[OA\Get(
        operationId: 'getProductFacets',
        summary: 'Product list facets',
        description: 'The counts for the filters of the product list (`GET /api/v1/products`) with the same filters: each one '
            .'computed with every condition of the search except its own. The page, the page size and the sort play no part. '
            .'Send `option`, `parameter` and `brand` as repeated keys. The response is public, kept for 60 s and tagged for '
            .'purging, so a new price or stock level can show in the filters after up to a minute.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'category', in: 'query', required: false, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Search phrase, as in `GET /api/v1/products`; small typos only when it matches no product exactly, the same rule as the list.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
            new OA\Parameter(name: 'option', in: 'query', required: false, description: 'Wanted variant option as `<axis>:<value>`, as in `GET /api/v1/products`.', style: 'form', explode: true, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', minLength: 3), maxItems: 50)),
            new OA\Parameter(name: 'parameter', in: 'query', required: false, description: 'Wanted filterable parameter as `<name>:<value>`, as in `GET /api/v1/products`.', style: 'form', explode: true, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', minLength: 3), maxItems: 50)),
            new OA\Parameter(name: 'brand', in: 'query', required: false, description: 'Wanted brand, as in `GET /api/v1/products`.', style: 'form', explode: true, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', minLength: 1, maxLength: 60), maxItems: 20)),
            new OA\Parameter(name: 'priceMin', in: 'query', required: false, description: 'Lowest gross price of a buyable variant, in grosze.', schema: new OA\Schema(type: 'integer', minimum: 0)),
            new OA\Parameter(name: 'priceMax', in: 'query', required: false, description: 'Highest gross price of a buyable variant, in grosze; not lower than `priceMin`.', schema: new OA\Schema(type: 'integer', minimum: 0)),
            new OA\Parameter(name: 'available', in: 'query', required: false, description: 'Only products with a variant that can be bought now. The only accepted value is `true`.', schema: new OA\Schema(type: 'boolean', enum: [true])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The facets.', content: new OA\JsonContent(ref: '#/components/schemas/ProductFacets')),
            new ProblemResponse(400, 'Invalid query parameters (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'The `category` filter names a category that does not exist (problem details).'),
            new OA\Response(
                response: 503,
                description: 'The search service is unavailable or busy (problem details with a `detail` for the client and '
                    .'`Retry-After`), or a token was sent and the keys of its issuer cannot be fetched (problem details without detail).',
                headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only when the search is unavailable or busy).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    public function __invoke(Request $request, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ProductFacetsQuery $query = new ProductFacetsQuery()): JsonResponse
    {
        $filters = ListingFilters::of($request, $this->validator);

        try {
            /** @var ProductFacets $facets */
            $facets = $this->handle(new GetProductFacets(
                $query->category,
                $query->phrase(),
                $filters->options,
                $query->priceMin(),
                $query->priceMax(),
                ListProductsQuery::AVAILABLE === $query->available,
                $filters->brands,
                $filters->parameters,
            ));
        } catch (SearchUnavailable $cause) {
            throw new ProductListUnavailable($cause);
        }

        $response = new JsonResponse($facets);
        $response->setPublic();
        $response->setMaxAge(60);
        // The tags of the list without its products: a changed product drops the facets of its categories and their
        // ancestors with their listings (StorefrontCatalogCache, F9); the facets without a category live their 60 s.
        $this->cacheTagger->tag($response, [
            CacheTags::CATALOG,
            ...(null === $query->category ? [] : [CacheTags::category($query->category)]),
        ]);

        return $response;
    }
}
