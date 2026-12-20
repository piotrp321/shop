<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Command\ChangeWarehouse;
use App\Inventory\Application\Command\CreateWarehouse;
use App\Inventory\Application\Query\GetWarehouse;
use App\Inventory\Application\Query\ListWarehouses;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * The warehouses of the panel (docs/features/warehouses/spec.md, M1–M4). Reading them takes
 * `inventory.stock.view`, creating and changing them `inventory.warehouses.manage`.
 */
final readonly class WarehousesController
{
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/admin/warehouses', name: 'inventory_list_warehouses', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function list(): JsonResponse
    {
        $warehouses = $this->queryBus->dispatch(new ListWarehouses())->last(HandledStamp::class)?->getResult();
        \assert(\is_array($warehouses));
        /** @var list<WarehouseSummary> $warehouses */

        return new JsonResponse(new WarehouseListResponse(array_map(
            static fn (WarehouseSummary $warehouse): WarehouseResponse => WarehouseResponse::of($warehouse),
            $warehouses,
        )));
    }

    #[Route('/api/v1/admin/warehouses', name: 'inventory_create_warehouse', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::INVENTORY_WAREHOUSES_MANAGE)]
    public function create(#[RequiredKeysBody] CreateWarehouseRequest $warehouse): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($warehouse->code) && \is_string($warehouse->name) && \is_int($warehouse->priority));

        $id = Uuid::v7()->toRfc4122();
        $this->commandBus->dispatch(new CreateWarehouse($id, $warehouse->code, $warehouse->name, $warehouse->priority, self::text($warehouse->street), self::text($warehouse->postalCode), self::text($warehouse->city), self::text($warehouse->contactPerson), self::text($warehouse->email), self::text($warehouse->phone)));

        $response = $this->respond($id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/warehouses/'.$id);

        return $response;
    }

    #[Route('/api/v1/admin/warehouses/{id}', name: 'inventory_change_warehouse', requirements: ['id' => self::UUID], methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::INVENTORY_WAREHOUSES_MANAGE)]
    public function change(string $id, #[RequiredKeysBody] ChangeWarehouseRequest $warehouse): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($warehouse->name) && \is_int($warehouse->priority) && \is_int($warehouse->version));

        $this->commandBus->dispatch(new ChangeWarehouse($id, $warehouse->name, $warehouse->priority, self::text($warehouse->street), self::text($warehouse->postalCode), self::text($warehouse->city), self::text($warehouse->contactPerson), self::text($warehouse->email), self::text($warehouse->phone), $warehouse->version));

        return $this->respond($id, Response::HTTP_OK);
    }

    /**
     * An optional text of a body already validated: a string or none.
     */
    private static function text(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    private function respond(string $id, int $status): JsonResponse
    {
        $warehouse = $this->queryBus->dispatch(new GetWarehouse($id))->last(HandledStamp::class)?->getResult();
        if (!$warehouse instanceof WarehouseSummary) {
            throw new WarehouseNotFound();
        }

        return new JsonResponse(WarehouseResponse::of($warehouse), $status);
    }
}
