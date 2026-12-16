<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Application\Port\CategoryReindexBatches;
use App\Catalog\Application\Port\CategoryReindexRuns;
use App\Catalog\Domain\Category\CategoryId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The run and its first step in one transaction of command.bus. A category deleted since the promotion was saved has
 * no products in the index, so its run ends in its first step.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RefreshCategoryPricesHandler
{
    public function __construct(private CategoryReindexRuns $runs, private CategoryReindexBatches $batches)
    {
    }

    public function __invoke(RefreshCategoryPrices $command): void
    {
        $this->batches->send($this->runs->startPriceRefresh(CategoryId::fromString($command->categoryId)), 0);
    }
}
