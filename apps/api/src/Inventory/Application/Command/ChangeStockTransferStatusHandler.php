<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Application\Audit\InventoryAudit;
use App\Inventory\Domain\Stock\PhysicalStockLimitExceeded;
use App\Inventory\Domain\Stock\StockChangeOrigin;
use App\Inventory\Domain\Stock\StockItem;
use App\Inventory\Domain\Stock\StockItemRepository;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\StockTransferModifiedConcurrently;
use App\Inventory\Domain\Transfer\StockTransferNotFound;
use App\Inventory\Domain\Transfer\StockTransferRepository;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Transfer\TransferShortage;
use App\Inventory\Domain\Transfer\TransferStateConflict;
use App\Inventory\Domain\Transfer\TransferStep;
use App\Inventory\Domain\Transfer\TransferTransition;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Moves a transfer and the stock of its lines in one transaction (docs/features/stock-transfers/spec.md, T2–T3). The
 * transfer row is locked first, so two transitions of one transfer run one after another and the later one sees the
 * status the earlier one left; then the stocks of the lines are locked in ascending variant id, as for a reservation.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeStockTransferStatusHandler
{
    public function __construct(
        private StockTransferRepository $transfers,
        private StockItemRepository $stock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws StockTransferNotFound
     * @throws StockTransferModifiedConcurrently when the transfer is not at the expected version
     * @throws TransferStateConflict             when the transition is not allowed from the status
     * @throws TransferShortage                  when the source cannot give every line at the dispatch
     * @throws PhysicalStockLimitExceeded        when a warehouse would get a variant above 1 000 000 units
     */
    public function __invoke(ChangeStockTransferStatus $command): void
    {
        $transfer = $this->transfers->lock($command->transferId) ?? throw new StockTransferNotFound();
        if ($transfer->version() !== $command->expectedVersion) {
            throw new StockTransferModifiedConcurrently();
        }
        $statusBefore = $transfer->status()->value;
        $step = new TransferStep(new \DateTimeImmutable(), $command->actorName);
        $origin = StockChangeOrigin::staff($command->actorId, $command->actorName);

        switch ($command->transition) {
            case TransferTransition::Dispatch:
                $transfer->dispatch($step);
                $this->dispatch($transfer, $origin);
                break;
            case TransferTransition::Receive:
                $transfer->receive($step);
                $this->putIn($transfer, $transfer->destination(), $origin);
                break;
            case TransferTransition::Cancel:
                if ($transfer->cancel($step)) {
                    $this->putIn($transfer, $transfer->source(), $origin);
                }
                break;
        }

        $this->transfers->save($transfer);
        $this->audit->record(AuditChange::action(
            InventoryAudit::stockTransfer(),
            $transfer->id(),
            $transfer->reference(),
            InventoryAudit::STATUS_CHANGED,
            ['status' => $statusBefore],
            ['status' => $transfer->status()->value],
        ));
    }

    /**
     * Every line is checked before any leaves the shelf, so the shortage lists all short lines.
     *
     * @throws TransferShortage
     */
    private function dispatch(StockTransfer $transfer, StockChangeOrigin $origin): void
    {
        $items = $this->locked($transfer);
        $shortages = [];
        foreach ($transfer->lines() as $line) {
            $transferable = ($items[$line->variantId->toString()] ?? null)?->transferableFrom($transfer->source()) ?? 0;
            if ($transferable < $line->quantity) {
                $shortages[] = ['variantId' => $line->variantId->toString(), 'sku' => $line->sku, 'requested' => $line->quantity, 'available' => $transferable];
            }
        }
        if ([] !== $shortages) {
            throw new TransferShortage($shortages);
        }

        foreach ($transfer->lines() as $line) {
            ($items[$line->variantId->toString()] ?? throw new \LogicException('A line without a shortage has a stock.'))->transferOut($transfer->source(), $line->quantity, $transfer->reference(), $origin);
        }
        $this->saveAll($items);
    }

    private function putIn(StockTransfer $transfer, WarehouseId $warehouse, StockChangeOrigin $origin): void
    {
        $items = $this->locked($transfer);
        foreach ($transfer->lines() as $line) {
            // The units in transit left a stock of the variant, and Catalog keeps a variant with an open transfer (T6).
            $item = $items[$line->variantId->toString()] ?? throw new \LogicException('A variant in transit has no stock.');
            $item->transferIn($warehouse, $line->quantity, $transfer->reference(), $origin);
        }
        $this->saveAll($items);
    }

    /**
     * @return array<string, StockItem> by variant id
     */
    private function locked(StockTransfer $transfer): array
    {
        $items = [];
        foreach ($this->stock->lockManyWithWarehouses(array_map(static fn (TransferLine $line) => $line->variantId, $transfer->lines())) as $item) {
            $items[$item->id()->toString()] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, StockItem> $items
     */
    private function saveAll(array $items): void
    {
        foreach ($items as $item) {
            $this->stock->save($item);
        }
    }
}
