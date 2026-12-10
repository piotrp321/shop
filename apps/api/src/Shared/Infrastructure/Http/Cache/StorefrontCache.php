<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

/**
 * The cache of the store in Varnish: the catalog reads of the API, the HTML of the catalog pages and the sitemap
 * (docs/features/frontend-cache/spec.md). Tags come from CacheTags only; every purge is hard (a purged object never
 * comes back as stale).
 */
interface StorefrontCache
{
    /**
     * Purges the tags now, with one request per part whose header stays within 4 KB (a repeated tag is sent once),
     * and once more after the delay of the second purge (PurgeStorefrontTags on the transport `scheduled`): a page
     * rendered from data read before the change and stored after the first purge is dropped by the second one (F8).
     * A purge of `catalog` or `pages` empties the cache anyway and has no second purge.
     *
     * @param list<string> $tags built by CacheTags, at least one
     *
     * @throws \InvalidArgumentException when no tag is given or a tag does not have the form of CacheTags; nothing is sent
     * @throws StorefrontCacheFailure    when Varnish did not take a part; the parts after it are not sent and no second
     *                                   purge is scheduled
     */
    public function invalidateTags(array $tags): void;

    /**
     * Purges the tags once (the second purge itself).
     *
     * @param list<string> $tags built by CacheTags, at least one
     *
     * @throws \InvalidArgumentException when no tag is given or a tag does not have the form of CacheTags; nothing is sent
     * @throws StorefrontCacheFailure
     */
    public function purgeTags(array $tags): void;

    /**
     * Purges the tag `catalog`: every catalog read of the API and every page of the catalog.
     *
     * @throws StorefrontCacheFailure
     */
    public function purgeAll(): void;

    /**
     * Purges the tag `pages`: every page of the catalog, not the reads of the API (after a deployment, F13).
     *
     * @throws StorefrontCacheFailure
     */
    public function purgePages(): void;

    /**
     * Expires every file of the sitemap (tag `sitemap`, set by the VCL on the responses of Garage); the VCL purges this
     * tag softly, so the previous file stays served while Garage does not answer.
     *
     * @throws StorefrontCacheFailure
     */
    public function purgeSitemap(): void;
}
