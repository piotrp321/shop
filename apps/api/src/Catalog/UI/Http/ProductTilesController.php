<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetProductTiles;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The tiles of the products named by the client (the page of the favourites, docs/features/wishlist/spec.md): the
 * list of a guest is known only to the browser. Not cached: every list is a different address.
 */
final class ProductTilesController
{
    use HandleTrait;

    private const string PARAMETER = 'productId';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly ValidatorInterface $validator,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/product-tiles', name: 'catalog_product_tiles', methods: ['GET'])]
    #[OA\Get(
        operationId: 'getProductTiles',
        summary: 'Tiles of the given products',
        description: 'The tiles of the published products with the given ids, in the order sent; a product that does not exist or '
            .'is a draft is left out. Send the ids as a repeated `productId` key (`?productId=<uuid>&productId=<uuid>`), 1 to 48. '
            .'Prices and availability come from `GET /api/v1/product-offers`.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(
                name: self::PARAMETER,
                in: 'query',
                required: true,
                description: 'Product ids (UUID), 1 to 48.',
                style: 'form',
                explode: true,
                schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), minItems: 1, maxItems: GetProductTiles::MAX_PRODUCTS),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The tiles that exist.',
                content: new OA\JsonContent(required: ['items'], properties: [
                    new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProductListItem')),
                ]),
            ),
            new ProblemResponse(400, 'No id, more than 48 ids, or an id that is not a UUID (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(503, 'A token was sent and the keys of its issuer cannot be fetched (problem details without technical details).'),
        ],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $query = new ProductTilesQuery(self::productIds($request));
        $violations = $this->validator->validate($query);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($query, $violations);
        }

        return new JsonResponse(['items' => $this->handle(new GetProductTiles($query->productId))]);
    }

    /**
     * Every value of the `productId` key of the raw query string, in the order sent (PHP keeps only the last value of
     * a repeated key without `[]`). The collecting stops one value past the limit, which the count constraint rejects.
     *
     * @return list<string>
     */
    private static function productIds(Request $request): array
    {
        $ids = [];
        foreach (explode('&', $request->server->getString('QUERY_STRING')) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            if (self::PARAMETER !== urldecode($name)) {
                continue;
            }
            $ids[] = urldecode($value);
            if (\count($ids) > GetProductTiles::MAX_PRODUCTS) {
                break;
            }
        }

        return $ids;
    }
}
