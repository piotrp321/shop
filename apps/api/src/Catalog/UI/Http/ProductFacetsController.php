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
