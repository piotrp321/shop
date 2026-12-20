<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetProductTiles;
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
