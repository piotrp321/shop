<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseModifiedConcurrently;
use App\Inventory\Domain\Warehouse\WarehouseName;
use App\Inventory\Domain\Warehouse\WarehouseNotFound;
use App\Inventory\Domain\Warehouse\WarehouseRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeWarehouseHandler
{
    public function __construct(private WarehouseRepository $warehouses)
    {
    }

    /**
     * @throws WarehouseNotFound
     * @throws WarehouseModifiedConcurrently the warehouse is no longer at the expected version
     * @throws InvalidWarehouse
     */
    public function __invoke(ChangeWarehouse $command): void
    {
        $name = WarehouseName::fromString($command->name);
        $contact = WarehouseContact::of($command->street, $command->postalCode, $command->city, $command->contactPerson, $command->email, $command->phone);
        $warehouse = $this->warehouses->lock(WarehouseId::fromString($command->id)) ?? throw new WarehouseNotFound();
        if ($warehouse->version() !== $command->expectedVersion) {
            throw new WarehouseModifiedConcurrently();
        }
        if ($warehouse->change($name, $command->priority, $contact)) {
            $this->warehouses->save($warehouse);
        }
    }
}
