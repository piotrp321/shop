<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Port\InvalidPriceListCursor;
use App\Pricing\Application\Query\ListBackofficePrices;
use App\Pricing\Application\Query\PriceList;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class BackofficePricesController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/prices', name: 'pricing_backoffice_prices', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::PRICING_PRICES_VIEW)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficePricesQuery $query = new BackofficePricesQuery()): JsonResponse
    {
        // The validation has accepted only texts here.
        $sort = \is_string($query->sort) ? $query->sort : null;
        $productId = \is_string($query->productId) ? $query->productId : null;

        try {
            /** @var PriceList $list */
            $list = $this->handle(new ListBackofficePrices($query->term(), $query->category, $query->after, $query->perPage, $sort, $productId));
        } catch (InvalidPriceListCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficePricesQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(PriceListResponse::of($list));
    }
}
