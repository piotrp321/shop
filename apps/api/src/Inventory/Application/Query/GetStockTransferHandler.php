<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\StockTransferReader;
use App\Inventory\Domain\Transfer\StockTransferNotFound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class GetStockTransferHandler
{
    public function __construct(private StockTransferReader $transfers)
    {
    }

    /**
     * @throws StockTransferNotFound
     */
    public function __invoke(GetStockTransfer $query): StockTransferDetail
    {
        return $this->transfers->detail($query->id) ?? throw new StockTransferNotFound();
    }
}
