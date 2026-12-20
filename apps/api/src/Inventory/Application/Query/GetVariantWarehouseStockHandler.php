<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\VariantCatalog;
use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Stock\VariantId;
use App\Inventory\Domain\Stock\VariantNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetVariantWarehouseStockHandler
{
    public function __construct(
        private VariantCatalog $variants,
        private WarehouseDirectory $warehouses,
    ) {
    }

    /**
     * Existence of the variant is decided by Catalog, like in the stock history: a variant without a stock has no
     * warehouse.
     *
     * @return list<VariantWarehouseStock> by priority, then by code
     *
     * @throws VariantNotFound
     */
    public function __invoke(GetVariantWarehouseStock $query): array
    {
        $variantId = VariantId::fromString($query->variantId);
        if (!$this->variants->exists($variantId)) {
            throw new VariantNotFound();
        }

        return $this->warehouses->stockOf([$variantId])[$variantId->toString()] ?? [];
    }
}
