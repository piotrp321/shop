<?php

declare(strict_types=1);

namespace App\Inventory\Application\Command;

use App\Inventory\Application\Audit\InventoryAudit;
use App\Inventory\Application\Port\VariantDescriptions;
use App\Inventory\Domain\Stock\StockNote;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Transfer\StockTransfer;
use App\Inventory\Domain\Transfer\StockTransferRepository;
use App\Inventory\Domain\Transfer\TransferKeyReused;
use App\Inventory\Domain\Transfer\TransferLine;
use App\Inventory\Domain\Transfer\TransferStep;
use App\Inventory\Domain\Warehouse\WarehouseId;
use App\Inventory\Domain\Warehouse\WarehouseRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateStockTransferHandler
{
    public function __construct(
        private StockTransferRepository $transfers,
        private WarehouseRepository $warehouses,
        private VariantDescriptions $variants,
        private AuditTrail $audit,
    ) {
    }

    /**
     * A key used before answers with its transfer when the request is the same, and is refused otherwise; the unique
     * index of the keys decides between two creations with one key at the same time (see StockTransferRepository::add()).
     *
     * @throws InvalidStockTransfer for an unknown warehouse or variant
     * @throws TransferKeyReused
     */
    public function __invoke(CreateStockTransfer $command): CreateStockTransferResult
    {
        $source = WarehouseId::fromString($command->sourceWarehouseId);
        $destination = WarehouseId::fromString($command->destinationWarehouseId);
        $note = StockNote::fromNullable($command->note);

        $existing = $this->transfers->findByKey($command->idempotencyKey);
        if (null !== $existing) {
            return $this->repeated($existing, $source, $destination, $command->lines, $note);
        }

        if (!$this->warehouses->exists($source)) {
            throw InvalidStockTransfer::unknownWarehouse('sourceWarehouseId');
        }
        if (!$this->warehouses->exists($destination)) {
            throw InvalidStockTransfer::unknownWarehouse('destinationWarehouseId');
        }
        $described = $this->variants->describe(array_map(static fn (array $line): VariantId => VariantId::fromString($line['variantId']), $command->lines));
        $lines = [];
        foreach ($command->lines as $index => $line) {
            $id = VariantId::fromString($line['variantId'])->toString();
            $variant = $described[$id] ?? throw InvalidStockTransfer::unknownVariant($index);
            $lines[] = new TransferLine(VariantId::fromString($id), $line['quantity'], $variant->sku, $variant->productId, $variant->productName, $variant->label);
        }

        $transfer = StockTransfer::create($command->transferId, $command->idempotencyKey, $source, $destination, $lines, $note, new TransferStep(new \DateTimeImmutable(), $command->actorName));
        $number = $this->transfers->add($transfer);
        if (null === $number) {
            // Another request with the key was stored after the lookup above.
            $stored = $this->transfers->findByKey($command->idempotencyKey) ?? throw new \LogicException('A transfer refused for its key is not stored.');

            return $this->repeated($stored, $source, $destination, $command->lines, $note);
        }

        $this->audit->record(AuditChange::created(InventoryAudit::stockTransfer(), $transfer->id(), StockTransfer::referenceOf($number), InventoryAudit::transferValues($transfer)));

        return new CreateStockTransferResult($transfer->id(), false);
    }

    /**
     * @param list<array{variantId: string, quantity: int}> $lines
     *
     * @throws TransferKeyReused
     */
    private function repeated(StockTransfer $stored, WarehouseId $source, WarehouseId $destination, array $lines, StockNote $note): CreateStockTransferResult
    {
        if (!$stored->isRequestOf($source, $destination, $lines, $note)) {
            throw new TransferKeyReused();
        }
        $this->audit->noChange();

        return new CreateStockTransferResult($stored->id(), true);
    }
}
