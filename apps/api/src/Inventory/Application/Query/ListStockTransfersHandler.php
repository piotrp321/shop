<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\StockTransferReader;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ListStockTransfersHandler
{
    public function __construct(private StockTransferReader $transfers)
    {
    }

    /**
     * One transfer more than the page is read to know whether a next page exists.
     */
    public function __invoke(ListStockTransfers $query): StockTransferPage
    {
        $rows = $this->transfers->page($query->status, $query->warehouseId, $query->after, $query->perPage + 1);
        if (\count($rows) <= $query->perPage) {
            return new StockTransferPage(array_map(static fn (array $row): StockTransferSummary => $row[1], $rows), null);
        }
        $rows = \array_slice($rows, 0, $query->perPage);

        return new StockTransferPage(array_map(static fn (array $row): StockTransferSummary => $row[1], $rows), (string) $rows[$query->perPage - 1][0]);
    }
}
