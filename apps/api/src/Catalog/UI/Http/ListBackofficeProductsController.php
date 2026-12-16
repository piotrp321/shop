<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\BackofficeProductList;
use App\Catalog\Application\Query\InvalidProductCursor;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Shared\UI\Http\BrandFilter;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ListBackofficeProductsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus, private readonly ValidatorInterface $validator)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/products', name: 'catalog_backoffice_products', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listBackofficeProducts',
        summary: 'Product list',
        description: 'A page of products, drafts included, sorted by name (by default) or by `sort`, then by id. Requires the `catalog.products.view` permission. Page with the opaque `next` cursor as `after`, with the same filters and sort (a cursor of another sort is a 400); the first page (without `after`) also has the `total` of the matching products, counted up to 10 000. The list is read from the search index; when the index cannot answer it is read from the database (the same filters, order and cursors, but slower) and `degraded` is true. '
            .'The category filter includes the subcategories and the products that have the category as an additional one; an unknown category gives 404. The search term is a literal part of the name, case-insensitive.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'A part of the product name, 2 to 100 characters once trimmed of white space and invisible characters at the ends, without control characters or line separators.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
            new OA\Parameter(name: 'category', in: 'query', required: false, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only drafts or only published products.', schema: new OA\Schema(type: 'string', enum: ['draft', 'published'])),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'The order: `name` (A to Z, the default), `-name`, `-updatedAt` (changed last first), `updatedAt` (changed first first), `price` or `-price` (by the lowest price of a buyable variant, products without one last; the search index only); the id breaks the ties.', schema: new OA\Schema(type: 'string', enum: BackofficeProductsQuery::SORTS, default: 'name')),
            new OA\Parameter(name: 'images', in: 'query', required: false, description: '`none`: only the products without images; combines with `q`, `category` and `status`.', schema: new OA\Schema(type: 'string', enum: ['none'])),
            new OA\Parameter(name: 'availability', in: 'query', required: false, description: '`available`: a variant can be bought now (a price and a unit in stock); `unavailable`: none can. Whatever the status. The search index only (see 503).', schema: new OA\Schema(type: 'string', enum: [BackofficeProductsQuery::AVAILABLE, BackofficeProductsQuery::UNAVAILABLE])),
            new OA\Parameter(name: 'priceMin', in: 'query', required: false, description: 'Lowest gross price of a buyable variant, in grosze, as in the listing of the store. The search index only.', schema: new OA\Schema(type: 'integer', minimum: 0)),
            new OA\Parameter(name: 'priceMax', in: 'query', required: false, description: 'Highest gross price of a buyable variant, in grosze; not lower than `priceMin`. The search index only.', schema: new OA\Schema(type: 'integer', minimum: 0)),
            new OA\Parameter(name: 'brand', in: 'query', required: false, description: 'Wanted brand, 1 to 60 characters, neither only white space nor with a control character or line separator, compared exactly; repeated for more (any of them), at most 20. The search index only.', style: 'form', explode: true, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', minLength: 1, maxLength: 60), maxItems: 20)),
            new OA\Parameter(name: 'imageSize', in: 'query', required: false, description: '`listing`: the image of an item in the `listing` size (the tiles of the grid) instead of `thumbnail`.', schema: new OA\Schema(type: 'string', enum: [BackofficeProductsQuery::LISTING_IMAGES])),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` cursor of the previous page of the same sort.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: BackofficeProductsQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: ListBackofficeProducts::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'A page of the product list. Possibly an empty one.',
                content: new OA\JsonContent(ref: new Model(type: ProductListResponse::class)),
            ),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.view` permission (problem details).'),
            new ProblemResponse(404, 'The `category` filter names a category that does not exist (problem details).'),
            new OA\Response(
                response: 503,
                description: 'The keys of the token issuer cannot be fetched (problem details without detail). A query of the database ran longer than its time limit (3 s) and was cancelled, or the search index cannot answer and the two places of the fallback to the database are taken, or the search index cannot answer a request with `availability`, `priceMin`, `priceMax`, `brand` or a price sort, which the database fallback does not have: problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only with a cancelled query or a refused fallback).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(Request $request, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeProductsQuery $query = new BackofficeProductsQuery()): JsonResponse
    {
        // The repeated `brand` keys, by the rule of the listing of the store.
        $brands = BrandFilter::fromQueryString($request->server->getString('QUERY_STRING'));
        $violations = $this->validator->validate($brands);
        if (\count($violations) > 0) {
            throw new ValidationFailedException($brands, $violations);
        }
        // The validation has accepted only a text here.
        $sort = \is_string($query->sort) ? $query->sort : null;

        try {
            /** @var BackofficeProductList $list */
            $list = $this->handle(new ListBackofficeProducts($query->term(), $query->category, $query->status, $query->after, $query->perPage, $sort, 'none' === $query->images, $query->offer($brands->brands()), BackofficeProductsQuery::LISTING_IMAGES === $query->imageSize));
        } catch (InvalidProductCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeProductsQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(ProductListResponse::of($list));
    }
}
