<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ListSimilarProducts;
use App\Catalog\Application\Query\ProductListItem;
use App\Catalog\Application\Query\ProductListUnavailable;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class SimilarProductsController
{
    use HandleTrait;

    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/products/{id}/similar', name: 'catalog_similar_products', requirements: ['id' => self::UUID], methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    #[OA\Get(
        operationId: 'listSimilarProducts',
        summary: 'Similar products',
        description: 'At most 8 published products that can be bought now, of the main category of the product, with a lowest '
            .'price of 50 to 200% of its own, those of the same brand first, then those sharing more filterable parameters. '
            .'Fewer matches give a shorter list; a product that is not published or has no price, also an unknown one, an empty '
            .'list. The response is public, kept for 60 s and tagged for purging.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Id of the product (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The similar products.', content: new OA\JsonContent(ref: '#/components/schemas/SimilarProducts')),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'The id is not a UUID (problem details).'),
            new OA\Response(
                response: 503,
                description: 'The search service is unavailable or busy (problem details with a `detail` for the client and '
                    .'`Retry-After`), or a token was sent and the keys of its issuer cannot be fetched (problem details without detail).',
                headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only when the search is unavailable or busy).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    public function __invoke(string $id): JsonResponse
    {
        try {
            /** @var list<ProductListItem> $items */
            $items = $this->handle(new ListSimilarProducts($id));
        } catch (SearchUnavailable $cause) {
            throw new ProductListUnavailable($cause);
        }

        $response = new JsonResponse(['items' => $items]);
        $response->setPublic();
        $response->setMaxAge(60);
        // No tag of the product itself: the list may be a day old (D6); the products on it drop it when they change.
        $this->cacheTagger->tag($response, [CacheTags::CATALOG, ...array_map(static fn (ProductListItem $item): string => CacheTags::product($item->id), $items)]);

        return $response;
    }
}
