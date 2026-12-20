<?php

declare(strict_types=1);

namespace App\Cart\UI\Http;

use App\Cart\Application\Query\GetProductOffers;
use App\Cart\Application\View\ProductOfferView;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The offers of the products of a page of the store list: one public, cacheable read for the whole page.
 */
final class ProductOffersController
{
    use HandleTrait;

    private const string PARAMETER = 'productId';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly ValidatorInterface $validator,
        private readonly CacheTagger $cacheTagger,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/product-offers', name: 'cart_product_offers', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    public function __invoke(Request $request): JsonResponse
    {
        $query = new ProductOffersQuery(self::productIds($request));
        $violations = $this->validator->validate($query);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($query, $violations);
        }

        /** @var list<ProductOfferView> $offers */
        $offers = $this->handle(new GetProductOffers($query->productId, withLowestPriorPrice: true));

        $response = new JsonResponse(new ProductOfferListResponse(array_map(
            static fn (ProductOfferView $offer): ProductOfferResponse => ProductOfferResponse::of($offer),
            $offers,
        )));
        $response->setPublic();
        $response->setMaxAge(60);
        // A safety net for changes without an event; the price and stock events purge the products' tags at once.
        $response->setSharedMaxAge(3600);
        $this->cacheTagger->tag($response, [
            CacheTags::CATALOG,
            ...array_map(CacheTags::product(...), $query->productId),
        ]);

        return $response;
    }

    /**
     * Every value of the `productId` key of the raw query string, in the order sent. PHP's own parsing keeps only the
     * last value of a repeated key without `[]`, so the string is read here. The collecting stops one value past the
     * limit (the count constraint rejects that), so a long list of ids is neither validated nor handed on in full.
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
            if (\count($ids) > GetProductOffers::MAX_PRODUCTS) {
                break;
            }
        }

        return $ids;
    }
}
