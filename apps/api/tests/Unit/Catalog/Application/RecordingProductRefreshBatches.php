<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Port\ProductRefreshBatches;

final class RecordingProductRefreshBatches implements ProductRefreshBatches
{
    /** @var list<array{string, int, list<string>}> [runId, batch, productIds] */
    public array $sent = [];

    public function send(string $runId, int $batch, array $productIds): void
    {
        $this->sent[] = [$runId, $batch, $productIds];
    }
}
