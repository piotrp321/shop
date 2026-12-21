<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Storefront;

use App\Catalog\Application\Event\CategoryTreeChanged;
use App\Catalog\Application\Port\CategoryTreeVersion;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A change of the category tree makes the menu, the breadcrumbs, the category pages, the listings and the redirects of
 * the whole catalog stale (spec ADMIN-FEATURES, 4 "Odświeżenie sklepu i reindeksacja"): purges the tag `catalog` in
 * Varnish (the reads of the API and the pages), once per event. Changes of the tree are rare, so the whole catalog is
 * invalidated instead of tags per category. First makes the copies of the tree in the API processes stale (CategoryTreeCache), so a page rendered after the purge
 * reads the new tree. Idempotent like every invalidation.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'events')]
final readonly class InvalidateStorefrontOnCategoryTreeChange
{
    public function __construct(private StorefrontCache $cache, private CategoryTreeVersion $treeVersion)
    {
    }

    /**
     * @throws StorefrontCacheFailure Varnish failed; Messenger retries the message
     * @throws \Throwable             the shared version is unavailable; Messenger retries the message
     */
    public function __invoke(CategoryTreeChanged $event): void
    {
        // A shared version that is down means every process reads the tree itself, so the purge must not wait for it.
        try {
            $this->treeVersion->bump();
        } catch (\Throwable $failure) {
            $this->cache->invalidateTags([CacheTags::CATALOG]);

            throw $failure;
        }
        $this->cache->invalidateTags([CacheTags::CATALOG]);
    }
}
