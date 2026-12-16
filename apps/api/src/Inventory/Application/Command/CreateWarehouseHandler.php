<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Application\Audit\InventoryAudit;
use App\Inventory\Domain\Warehouse\InvalidWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Inventory\Domain\Warehouse\WarehouseCode;
use App\Inventory\Domain\Warehouse\WarehouseCodeTaken;
use App\Inventory\Domain\Warehouse\WarehouseContact;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseLimitReached;
use App\Inventory\Domain\Warehouse\WarehouseName;
use App\Inventory\Domain\Warehouse\WarehouseRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The count of warehouses is taken under the lock that serialises creations, so concurrent creations cannot pass
 * the limit; the unique index of codes refuses a code another transaction took (docs/features/warehouses/spec.md, M2,
 * M3).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateWarehouseHandler
{
    public function __construct(private WarehouseRepository $warehouses, private AuditTrail $audit)
    {
    }

    /**
     * @throws InvalidWarehouse
     * @throws WarehouseLimitReached
     * @throws WarehouseCodeTaken
     */
    public function __invoke(CreateWarehouse $command): void
    {
        $warehouse = Warehouse::create(
            WarehouseId::fromString($command->id),
            WarehouseCode::fromString($command->code),
            WarehouseName::fromString($command->name),
            $command->priority,
            WarehouseContact::of($command->street, $command->postalCode, $command->city, $command->contactPerson, $command->email, $command->phone),
        );
        if ($this->warehouses->lockAndCount() >= Warehouse::LIMIT) {
            throw new WarehouseLimitReached();
        }
        $this->warehouses->add($warehouse);
        $this->audit->record(AuditChange::created(InventoryAudit::warehouse(), $command->id, $warehouse->name()->toString(), InventoryAudit::warehouseValues($warehouse)));
    }
}
