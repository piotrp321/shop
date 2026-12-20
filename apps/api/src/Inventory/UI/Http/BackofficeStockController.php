<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Application\Query\ListBackofficeStock;
use App\Inventory\Application\Query\StockList;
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

final class BackofficeStockController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/stock', name: 'inventory_backoffice_stock', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeStockQuery $query = new BackofficeStockQuery()): JsonResponse
    {
        // The validation has accepted only a text here.
        $level = \is_string($query->level) ? $query->level : null;
        $sort = \is_string($query->sort) ? $query->sort : null;
        $productId = \is_string($query->productId) ? $query->productId : null;
        $warehouseId = \is_string($query->warehouseId) ? $query->warehouseId : null;

        try {
            /** @var StockList $list */
            $list = $this->handle(new ListBackofficeStock($query->term(), $query->category, $query->after, $query->perPage, $sort, $level, $productId, $warehouseId));
        } catch (InvalidStockListCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeStockQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(StockListResponse::of($list));
    }
}
