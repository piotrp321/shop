<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Application\Audit\InventoryAudit;
use App\Inventory\Application\Port\VariantCatalog;
use App\Inventory\Application\Port\VariantDescriptions;
use App\Inventory\Domain\Stock\InvalidReceiptKey;
use App\Inventory\Domain\Stock\InvalidStockNote;
use App\Inventory\Domain\Stock\InvalidStockQuantity;
use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Stock\ReceiptKeyReused;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockChangeSource;
use App\Inventory\Domain\Stock\StockItemRepository;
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
final readonly class ReceiveStockHandler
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
     * Locks the stock of the variant (creating it if needed) before it looks the key up, so receipts of one variant
     * run one after another and a receipt sent again sees the one sent first. A key used before answers with the
     * stock as it is now when the receipt is the same one, and is refused otherwise. The unique index of receipt keys
     * catches a key received into two variants at the same time (see StockItemRepository::save()).
     *
     * @throws InvalidReceiptKey
     * @throws InvalidStockNote
     * @throws VariantNotFound
     * @throws UnknownWarehouse
     * @throws ReceiptKeyReused
     * @throws InvalidStockQuantity
     * @throws PhysicalStockLimitExceeded
     */
    public function __invoke(ReceiveStock $command): ReceiveStockResult
    {
        $key = ReceiptKey::fromString($command->receiptKey);
        $note = StockNote::fromNullable($command->note);
        $origin = match ($command->source) {
            StockChangeSource::Staff => StockChangeOrigin::staff($command->actorId ?? '', $command->actorName ?? ''),
            StockChangeSource::Seed => StockChangeOrigin::seed(),
            StockChangeSource::System => throw new \LogicException('The system never receives stock.'),
        };
        $variantId = VariantId::fromString($command->variantId);
        if (!$this->catalog->exists($variantId)) {
            throw new VariantNotFound();
        }
        $warehouseId = WarehouseId::fromString($command->warehouseId);
        if (!$this->warehouses->exists($warehouseId)) {
            throw new UnknownWarehouse();
        }

        $item = $this->stock->lockOrCreate($variantId);

        $receipt = $this->stock->findReceipt($key);
        if (null !== $receipt) {
            if (!$receipt->isReceiptOf($variantId, $warehouseId, $command->quantity, $note)) {
                throw new ReceiptKeyReused();
            }

            $this->audit->noChange();

            return new ReceiveStockResult(StockView::of($item, $warehouseId), true);
        }

        $before = ['warehousePhysical' => $item->physicalIn($warehouseId), 'physical' => $item->physical()];
        $item->receive($warehouseId, $command->quantity, $key, $note, $origin);
        $this->stock->save($item);
        // The seed is no operation of the staff.
        if (StockChangeSource::Staff === $command->source) {
            $this->audit->record(AuditChange::action(
                InventoryAudit::variantStock(),
                $variantId->toString(),
                InventoryAudit::variantLabel($this->descriptions->describe([$variantId])[$variantId->toString()] ?? null),
                InventoryAudit::RECEIVED,
                $before,
                ['warehouseId' => $warehouseId->toString(), 'quantity' => $command->quantity, 'warehousePhysical' => $item->physicalIn($warehouseId), 'physical' => $item->physical()],
            ));
        }

        return new ReceiveStockResult(StockView::of($item, $warehouseId), false);
    }
}
