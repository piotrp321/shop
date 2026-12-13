<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * Sends a batch of products of a price refresh to the workers of the index, which reindex them on the live index and
 * invalidate their pages (docs/features/promotions/spec.md, R9).
 */
interface ProductRefreshBatches
{
    /**
     * @param list<string> $productIds 1..500 product ids
     */
    public function send(string $runId, int $batch, array $productIds): void;
}
