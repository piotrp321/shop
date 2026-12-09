<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\WarehouseDirectory;
use App\Inventory\Domain\Warehouse\WarehouseId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportWarehousesHandler
{
    public function __construct(private WarehouseDirectory $warehouses)
    {
    }

    /**
     * The warehouses by id, a key that does not change while the export runs, so a revised warehouse is exported once (E4).
     * A warehouse has no moment of creation and is never deleted, so there is no time boundary; one warehouse more than
     * the limit is read to tell the end.
     *
     * @throws \InvalidArgumentException when the cursor is not one of a page of this export
     */
    public function __invoke(ExportWarehouses $query): WarehouseExportPage
    {
        $warehouses = $this->warehouses->page(self::after($query->cursor), $query->limit + 1);
        $ended = \count($warehouses) <= $query->limit;
        $warehouses = \array_slice($warehouses, 0, $query->limit);
        $last = array_last($warehouses);

        return new WarehouseExportPage(
            $warehouses,
            null === $last ? ($query->cursor ?? []) : ['after' => $last->id],
            $ended,
        );
    }

    /**
     * @param array<string, mixed>|null $cursor
     */
    private static function after(?array $cursor): ?WarehouseId
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $after = $cursor['after'] ?? null;

        return \is_string($after) ? WarehouseId::fromString($after) : throw new \InvalidArgumentException('The cursor is not one of a page of the export of the warehouses.');
    }
}
