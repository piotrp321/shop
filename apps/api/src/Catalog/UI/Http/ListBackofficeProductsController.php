<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\BackofficeProductList;
use App\Catalog\Application\Query\InvalidProductCursor;
use App\Catalog\Application\Query\ListBackofficeProducts;
use App\Shared\UI\Http\BrandFilter;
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
