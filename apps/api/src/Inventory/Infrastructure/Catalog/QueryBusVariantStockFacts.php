<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Catalog;

use App\Catalog\Application\Port\VariantStockFacts;
use App\Inventory\Application\Query\GetStockLevels;
use App\Inventory\Application\Query\StockLevel;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Transfer\StockTransferRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Tells Catalog which variants have stock (physical or reserved), so that it refuses to remove them from their
 * product (decision A6 of CATALOG-ADMIN). One GetStockLevels on the query bus, read without a lock; a variant without
 * a stock record has none. A variant with a line of a created or in transit transfer is in use too: its units are on
 * the way, and the transfer still needs its stock (docs/features/stock-transfers/spec.md, T6). Catalog depends on Inventory in no layer: the port is Catalog's, the adapter Inventory's.
 */
final class QueryBusVariantStockFacts implements VariantStockFacts
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly StockTransferRepository $transfers,
    ) {
        $this->messageBus = $queryBus;
    }

    public function inUse(array $variantIds): array
    {
        if ([] === $variantIds) {
            return [];
        }

        // The open transfers first: a transfer that ends between the two reads (received or cancelled in transit) has
        // already put its units back on the stock the second read sees, so a variant is never missed by both.
        $ids = [];
        foreach ($variantIds as $id) {
            try {
                $ids[] = VariantId::fromString($id);
            } catch (\InvalidArgumentException) {
                // The stock query below refuses a malformed id with its own error.
            }
        }
        $inTransfers = $this->transfers->variantsInOpenTransfers($ids);
        $levels = $this->handle(new GetStockLevels($variantIds));
        \assert(\is_array($levels));

        $inUse = [];
        foreach ($levels as $level) {
            \assert($level instanceof StockLevel);
            if ($level->physical > 0 || $level->reserved > 0) {
                $inUse[] = $level->variantId;
            }
        }

        return array_values(array_unique([...$inUse, ...$inTransfers]));
    }
}
