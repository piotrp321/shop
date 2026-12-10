<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Purges the tags of the message once; a failure of Varnish is retried like every message of `scheduled`.
 * Idempotent: a purge only drops what is cached.
 */
#[AsMessageHandler(bus: 'indexing.bus')]
final readonly class PurgeStorefrontTagsHandler
{
    public function __construct(private StorefrontCache $cache)
    {
    }

    /**
     * @throws StorefrontCacheFailure                Varnish failed; Messenger retries the message
     * @throws UnrecoverableMessageHandlingException the message carries no tag or a malformed one
     */
    public function __invoke(PurgeStorefrontTags $message): void
    {
        try {
            $this->cache->purgeTags($message->tags);
        } catch (\InvalidArgumentException $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), previous: $e);
        }
    }
}
