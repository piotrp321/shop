<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetProductSearchStatus;
use App\Catalog\Application\Query\ProductSearchStatus;
use App\Catalog\Application\Search\SearchUnavailable;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ProductSearchStatusController
{
    use HandleTrait;

    /** Attribute of ProductVoter (Infrastructure): the controller only knows its name. */
    private const string VIEW_PRODUCTS = 'VIEW_PRODUCTS';

    /** A UUID in any letter case; anything else matches no route (404), like an unknown product. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const int RETRY_AFTER_SECONDS = 2;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/products/{id}/search-status', name: 'catalog_backoffice_product_search_status', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getProductSearchStatus',
        summary: 'Whether the product list shows a change of the product',
        description: 'Whether the search index, which the product list reads (Products, Prices, Stock), holds the product at the given `version` or a later one: the `version` that the command that changed the product (create, edit, publish, withdraw) answered with. The list shows the change once this is true, so the panel asks until it is, then refreshes the list. Read by a search only, so what a write has not made visible to a search yet does not count. Every staff member may read it.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Product id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'version', in: 'query', required: true, description: 'The version of the product (a positive integer) to look for in the index.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Whether the index holds the product at that version or a later one.',
                content: new OA\JsonContent(ref: new Model(type: ProductSearchStatusResponse::class)),
            ),
            new OA\Response(
                response: 400,
                description: 'The `version` is missing or is not a positive integer (problem details with `violations`).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 401,
                description: 'Missing or invalid access token (problem details, `WWW-Authenticate: Bearer`).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 404,
                description: 'No such product, or the id is not a UUID (problem details).',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 503,
                description: 'The search index cannot be reached (`Retry-After` tells the seconds to wait), or the keys of the token issuer cannot be fetched (problem details without detail).',
                headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only when the index cannot be reached).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    #[IsGranted(self::VIEW_PRODUCTS)]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ProductSearchStatusQuery $query): JsonResponse
    {
        try {
            /** @var ProductSearchStatus $status */
            $status = $this->handle(new GetProductSearchStatus($id, $query->version()));
        } catch (HandlerFailedException $failure) {
            // The sync bus wraps the handler's exception; only a transient failure of the index is a 503 to retry.
            $wrapped = $failure->getWrappedExceptions();
            if (1 === \count($wrapped) && reset($wrapped) instanceof SearchUnavailable) {
                throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, previous: $failure);
            }

            throw $failure;
        }

        $response = new JsonResponse(ProductSearchStatusResponse::of($status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
