<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Query\GetStockHistory;
use App\Inventory\Application\Query\InvalidStockHistoryCursor;
use App\Inventory\Application\Query\StockHistoryPage;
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

final class StockHistoryController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/stock-history', name: 'inventory_stock_history', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function __invoke(string $variantId, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StockHistoryQuery $query = new StockHistoryQuery()): JsonResponse
    {
        try {
            /** @var StockHistoryPage $page */
            $page = $this->handle(new GetStockHistory($variantId, $query->after, $query->perPage));
        } catch (InvalidStockHistoryCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(StockHistoryQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(StockHistoryResponse::of($page));
    }
}
