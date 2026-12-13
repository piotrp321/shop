<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Messaging;

use App\Catalog\Application\Port\ProductRefreshBatches;
use App\Catalog\Infrastructure\Search\ProductRefreshIndexer;
use App\Shared\Infrastructure\Indexing\IndexDocuments;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends a batch as IndexDocuments of the type `product-refresh` on indexing.bus, to the AMQP transport `indexing`
 * (with the confirmation of the broker). Sent inside the transaction of the step of the run: a step rolled back after
 * a send repeats it, and a batch indexed twice is harmless (external_gte).
 */
final readonly class MessengerProductRefreshBatches implements ProductRefreshBatches
{
    public function __construct(#[Autowire(service: 'indexing.bus')] private MessageBusInterface $indexingBus)
    {
    }

    public function send(string $runId, int $batch, array $productIds): void
    {
        $this->indexingBus->dispatch(new IndexDocuments(ProductRefreshIndexer::TYPE, $productIds, $runId, $batch));
    }
}
