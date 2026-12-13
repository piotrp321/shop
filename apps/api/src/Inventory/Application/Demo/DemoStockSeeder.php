<?php

declare(strict_types=1);

namespace App\Inventory\Application\Demo;

use App\Inventory\Application\Command\CreateEmptyStock;
use App\Inventory\Application\Command\CreateWarehouse;
use App\Inventory\Application\Command\ReceiveStock;
use App\Inventory\Application\Port\CatalogVariant;
use App\Inventory\Application\Port\VariantsForInventory;
use App\Inventory\Domain\Warehouse\Warehouse;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates the warehouses of the list, then gives every Catalog variant, matched by its key, its demo stock through the
 * `command.bus` (injected by the parameter name): a receipt with the source `seed` into each warehouse with units,
 * keyed `seed:<variantId>` in the main warehouse and `seed:<variantId>:<CODE>` in another, or an empty stock record
 * when no warehouse has any. Variants are read in batches, so the catalog is never held in memory.
 */
final readonly class DemoStockSeeder
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private VariantsForInventory $variants,
        private MessageBusInterface $commandBus,
    ) {
    }

    /**
     * @return list<string> keys of the variants no pattern matches, in id order
     */
    public function unmatchedKeys(DemoStockList $stock): array
    {
        $unmatched = [];
        foreach ($this->allVariants() as $variant) {
            if (null === $stock->quantityFor($variant->key)) {
                $unmatched[] = $variant->key;
            }
        }

        return $unmatched;
    }

    /**
     * Each warehouse and each stock is set in its own transaction. The variants must have no stock yet and only the
     * main warehouse may exist (see InventoryReset).
     *
     * @return int the number of stocks set
     *
     * @throws \RuntimeException at the first variant no pattern matches
     */
    public function seed(DemoStockList $stock): int
    {
        $codes = [];
        foreach ($stock->warehouses() as $warehouse) {
            $this->commandBus->dispatch(new CreateWarehouse($warehouse->id, $warehouse->code, $warehouse->name, $warehouse->priority, $warehouse->street, $warehouse->postalCode, $warehouse->city, $warehouse->contactPerson, $warehouse->email, $warehouse->phone));
            $codes[strtolower($warehouse->id)] = strtoupper($warehouse->code);
        }

        $count = 0;
        foreach ($this->allVariants() as $variant) {
            $units = $stock->unitsFor($variant->key)
                ?? throw new \RuntimeException(\sprintf('No demo stock pattern matches the variant "%s".', $variant->key));
            $variantId = $variant->id->toString();
            $units = array_filter($units, static fn (int $count): bool => $count > 0);
            if ([] === $units) {
                $this->commandBus->dispatch(new CreateEmptyStock($variantId));
            }
            foreach ($units as $warehouseId => $quantity) {
                $key = Warehouse::MAIN_ID === $warehouseId ? 'seed:'.$variantId : \sprintf('seed:%s:%s', $variantId, $codes[$warehouseId]);
                $this->commandBus->dispatch(ReceiveStock::bySeed($variantId, $warehouseId, $quantity, $key));
            }
            ++$count;
        }

        return $count;
    }

    /**
     * @return iterable<CatalogVariant>
     */
    private function allVariants(): iterable
    {
        $after = null;
        do {
            $batch = $this->variants->page($after, self::BATCH_SIZE);
            yield from $batch;
            $after = [] === $batch ? null : $batch[\count($batch) - 1]->id;
        } while (self::BATCH_SIZE === \count($batch));
    }
}
