<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductSnapshots;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ReleaseProductSnapshotHandler
{
    public function __construct(private ProductSnapshots $snapshots)
    {
    }

    public function __invoke(ReleaseProductSnapshot $query): null
    {
        $this->snapshots->release($query->cursor);

        return null;
    }
}
