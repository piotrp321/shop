<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ListProducts;
use App\Catalog\Application\Query\ProductListItem;
use App\Catalog\Application\Query\ProductListUnavailable;
use App\Catalog\Application\Query\ProductPage;
use App\Catalog\Application\Search\ProductSort;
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

final class ListProductsController
{
    use HandleTrait;

    public function __construct(
        MessageBusInterface $queryBus,
        private readonly CacheTagger $cacheTagger,
        private readonly ValidatorInterface $validator,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/products', name: 'catalog_product_list', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(Request $request, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ListProductsQuery $query = new ListProductsQuery()): JsonResponse
    {
        $filters = ListingFilters::of($request, $this->validator);

        try {
            /** @var ProductPage $page */
            $page = $this->handle(new ListProducts(
                $query->category,
                $query->page,
                $query->perPage,
                $query->phrase(),
                $filters->options,
                $query->priceMin(),
                $query->priceMax(),
                ListProductsQuery::AVAILABLE === $query->available,
                null === $query->sort ? null : ProductSort::from($query->sort),
                $filters->brands,
                $filters->parameters,
                ListProductsQuery::WITHOUT_COUNT !== $query->count,
            ));
        } catch (SearchUnavailable $cause) {
            // Only a transient search failure becomes a 503 with Retry-After (spec overload-protection, R2), already
            // logged as `search_unavailable` by the search.
            throw new ProductListUnavailable($cause);
        }

        $response = new JsonResponse($page);
        $response->setPublic();
        $response->setMaxAge(60);
        // The tag of the category drops the list with the listing of the category (docs/features/frontend-cache/spec.md, F9).
        $this->cacheTagger->tag($response, [
            CacheTags::CATALOG,
            ...(null === $query->category ? [] : [CacheTags::category($query->category)]),
            ...array_map(static fn (ProductListItem $item): string => CacheTags::product($item->id), $page->items),
        ]);

        return $response;
    }
}
