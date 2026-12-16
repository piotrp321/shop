<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Application\Audit\InventoryAudit;
use App\Inventory\Application\Port\VariantCatalog;
use App\Inventory\Application\Port\VariantDescriptions;
use App\Inventory\Domain\Stock\CorrectionBelowReserved;
use App\Inventory\Domain\Stock\CorrectionReason;
use App\Inventory\Domain\Stock\InvalidCorrectionReason;
use App\Inventory\Domain\Stock\InvalidStockNote;
use App\Inventory\Domain\Stock\InvalidStockQuantity;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Stock\StockModifiedConcurrently;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\VariantNotFound;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CorrectStockHandler
{
    public function __construct(
        private StockItemRepository $stock,
        private VariantCatalog $catalog,
        private WarehouseRepository $warehouses,
        private VariantDescriptions $descriptions,
        private AuditTrail $audit,
    ) {
    }

    /**
     * The version is compared once the stock is locked, so a change committed since the staff member's view is a
     * conflict and nothing is overwritten. A variant without a stored stock is corrected with the null version; its
     * stock is created only when the count changes it (counting nothing stores nothing). The null version also takes
     * an empty stock (0/0, version 0) stored meanwhile, e.g. by the sync of the stock records after a product event:
     * it equals no stock at all. Any other stock created by another transaction in the meantime is a conflict.
     *
     * @return StockView the stock as saved, or as stored when nothing changed
     *
     * @throws InvalidCorrectionReason
     * @throws InvalidStockNote
     * @throws VariantNotFound
     * @throws UnknownWarehouse
     * @throws StockModifiedConcurrently
     * @throws InvalidStockQuantity
     * @throws CorrectionBelowReserved
     */
    public function __invoke(CorrectStock $command): StockView
    {
        $reason = CorrectionReason::fromString($command->reason);
        $note = StockNote::fromNullable($command->note);
        $origin = StockChangeOrigin::staff($command->actorId, $command->actorName);
        $variantId = VariantId::fromString($command->variantId);
        if (!$this->catalog->exists($variantId)) {
            throw new VariantNotFound();
        }
        $warehouseId = WarehouseId::fromString($command->warehouseId);
        if (!$this->warehouses->exists($warehouseId)) {
            throw new UnknownWarehouse();
        }

        $item = $this->stock->lockManyWithWarehouses([$variantId])[0] ?? null;
        if (null === $item) {
            if (null !== $command->expectedVersion) {
                throw new StockModifiedConcurrently();
            }
            $unstored = StockItem::unstored($variantId);
            if (!$unstored->correct($warehouseId, $command->countedPhysical, $reason, $note, $origin)) {
                $this->noChange($command);

                return StockView::unstored($unstored, $warehouseId);
            }
            $item = $this->stock->lockOrCreate($variantId);
            if (!self::takes($command->expectedVersion, $item)) {
                throw new StockModifiedConcurrently();
            }
        } elseif (!self::takes($command->expectedVersion, $item)) {
            throw new StockModifiedConcurrently();
        }

        $before = ['warehousePhysical' => $item->physicalIn($warehouseId), 'physical' => $item->physical()];
        if ($item->correct($warehouseId, $command->countedPhysical, $reason, $note, $origin)) {
            $this->stock->save($item);
            if ($command->audited) {
                $this->audit->record(AuditChange::action(
                    InventoryAudit::variantStock(),
                    $variantId->toString(),
                    InventoryAudit::variantLabel($this->descriptions->describe([$variantId])[$variantId->toString()] ?? null),
                    InventoryAudit::CORRECTED,
                    $before,
                    ['warehouseId' => $warehouseId->toString(), 'quantity' => $command->countedPhysical - $before['warehousePhysical'], 'reason' => $reason->value, 'warehousePhysical' => $item->physicalIn($warehouseId), 'physical' => $item->physical()],
                ));
            }
        } else {
            $this->noChange($command);
        }

        return StockView::of($item, $warehouseId);
    }

    private function noChange(CorrectStock $command): void
    {
        if ($command->audited) {
            $this->audit->noChange();
        }
    }

    /**
     * Whether the version the staff member saw is that of the stock: the null version (no stock) takes an empty
     * stock (0/0, version 0), which equals no stock at all; every change raises the version above 0.
     */
    private static function takes(?int $expectedVersion, StockItem $item): bool
    {
        return ($expectedVersion ?? 0) === $item->version();
    }
}
