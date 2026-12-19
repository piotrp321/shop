<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\StorefrontCatalogCache;

/**
 * The end of a reindexing run, in the transaction of command.bus of whoever saw it complete (the last step of the
 * producer or the last batch the workers counted): the run is finished and the catalog is invalidated in the store
 * again, because the first invalidation came with the change, before the documents were rewritten. A price refresh
 * changed only the prices of its products, whose pages their batches already invalidated. A failed invalidation
 * throws, so the finish is rolled back and the retry tries both again.
 */
final readonly class CategoryReindexCompletion
{
    public function __construct(
        private CategoryReindexRuns $runs,
        private StorefrontCatalogCache $storefront,
        private Clock $clock,
    ) {
    }

    /**
     * @throws \RuntimeException Varnish did not take the invalidation
     */
    public function complete(CategoryReindexRun $run): void
    {
        $this->runs->finish($run->id, $this->clock->now());
        if (!$run->priceRefresh) {
            $this->storefront->invalidateCatalog();
        }
    }
}
