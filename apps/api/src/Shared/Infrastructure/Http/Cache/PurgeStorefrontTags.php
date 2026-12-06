<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

/**
 * A purge of tags in Varnish only, sent with a delay (docs/features/frontend-cache/spec.md, F6, F7).
 */
final readonly class PurgeStorefrontTags
{
    /**
     * @param list<string> $tags
     * @param bool         $revalidate whether the store revalidates the tags first: the second purge of a product, whose
     *                                 ISR entry a render that began before the first revalidation may have written stale
     */
    public function __construct(public array $tags, public bool $revalidate = false)
    {
    }
}
