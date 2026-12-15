<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Query\GetVariantWarehouseStock;
use App\Inventory\Application\Query\VariantWarehouseStock;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class VariantWarehouseStockController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/stock/warehouses', name: 'inventory_variant_warehouse_stock', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getVariantWarehouseStock',
        summary: 'Stock of a product variant in each warehouse',
        description: 'The physical units of a product variant in each warehouse it has units in, by the priority of the '
            .'warehouse, then by its code; their sum is the physical stock of the variant. Requires the `inventory.stock.view` permission. '
            .'A variant that exists but has no stock has an empty list.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'variantId', in: 'path', required: true, description: 'Variant id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The warehouses of the variant. Possibly none.', content: new OA\JsonContent(ref: new Model(type: VariantWarehouseStockListResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.view` permission (problem details).'),
            new ProblemResponse(404, 'No such variant, or the id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function __invoke(string $variantId): JsonResponse
    {
        /** @var list<VariantWarehouseStock> $stock */
        $stock = $this->handle(new GetVariantWarehouseStock($variantId));

        return new JsonResponse(new VariantWarehouseStockListResponse(array_map(VariantWarehouseStockResponse::of(...), $stock)));
    }
}
