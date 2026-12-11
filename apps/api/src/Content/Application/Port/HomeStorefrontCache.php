<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

/**
 * The cache of the home page of the store (Varnish, tag `home`).
 */
interface HomeStorefrontCache
{
    /**
     * Drops the cached home page. Never throws: the write that called it is already committed, and a page that stays
     * for the 30 s of its TTL harms nothing, so a failure of the cache is logged and not passed on.
     */
    public function homeChanged(): void;
}
