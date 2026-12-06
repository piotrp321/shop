<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Idempotent: a purge only drops what is cached. A failed purge is retried by the transport.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class PurgeStorefrontTagsHandler
{
    public function __construct(private StorefrontCache $cache)
    {
    }

    public function __invoke(PurgeStorefrontTags $message): void
    {
        $this->cache->purgeTags($message->tags, $message->revalidate);
    }
}
