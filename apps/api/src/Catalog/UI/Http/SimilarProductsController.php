<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Address\ProductPublicId;
use App\Catalog\Application\Query\ListSimilarProducts;
use App\Catalog\Application\Query\ProductListItem;
use App\Catalog\Application\Query\ProductListUnavailable;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class SimilarProductsController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/products/{publicId}/similar', name: 'catalog_similar_products', requirements: ['publicId' => ProductPublicId::PATTERN], methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(string $publicId): JsonResponse
    {
        $number = ProductPublicId::parse($publicId);
        try {
            /** @var list<ProductListItem> $items */
            $items = null === $number ? [] : $this->handle(new ListSimilarProducts($number));
        } catch (SearchUnavailable $cause) {
            throw new ProductListUnavailable($cause);
        }

        $response = new JsonResponse(['items' => $items]);
        $response->setPublic();
        $response->setMaxAge(60);
        // No tag of the product itself: the list may be a day old (D6); the products on it drop it when they change.
        // An empty list (also of an unknown number or a draft, read with its page) has the tag of the page, as the 404 of
        // the product: a page rendered just after the publication must not keep an empty shelf.
        $tags = [CacheTags::CATALOG, ...array_map(static fn (ProductListItem $item): string => CacheTags::product($item->id), $items)];
        if ([] === $items && null !== $number) {
            $tags[] = CacheTags::productPage($number);
        }
        $this->cacheTagger->tag($response, $tags);

        return $response;
    }
}
