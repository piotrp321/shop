<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

/**
 * The second purge of tags in Varnish, sent with a delay by StorefrontCache::invalidateTags() on the transport
 * `scheduled` (docs/features/frontend-cache/spec.md, F8, F9).
 */
final readonly class PurgeStorefrontTags
{
    /**
     * @param list<string> $tags built by CacheTags
     */
    public function __construct(public array $tags)
    {
    }
}
