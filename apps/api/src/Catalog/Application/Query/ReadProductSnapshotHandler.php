<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\ProductSnapshots;
use App\Catalog\Domain\Product\ProductStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ReadProductSnapshotHandler
{
    public function __construct(private ProductSnapshots $snapshots)
    {
    }

    public function __invoke(ReadProductSnapshot $query): ProductSnapshotPage
    {
        return $this->snapshots->read(
            $query->term,
            $query->categoryId,
            null === $query->status ? null : ProductStatus::from($query->status),
            $query->withoutImages,
            $query->cursor,
            $query->limit,
            $query->offer,
        );
    }
}
