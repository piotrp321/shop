<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Purges the listings waiting in ListingPurges in Varnish, then schedules the second purge. A failure leaves them in
 * the set and the message is retried.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class FlushListingPurgesHandler
{
    public function __construct(
        private ListingPurges $listings,
        private StorefrontCache $cache,
        #[Autowire(service: 'indexing.bus')] private MessageBusInterface $bus,
        private int $secondPurgeDelayMs = 30000,
    ) {
    }

    public function __invoke(FlushListingPurges $message): void
    {
        $tags = $this->listings->take();
        if ([] === $tags) {
            return;
        }
        $this->cache->purgeTags($tags);
        $this->listings->done($tags);
        $this->bus->dispatch(new PurgeStorefrontTags($tags), [new DelayStamp($this->secondPurgeDelayMs)]);
    }
}
