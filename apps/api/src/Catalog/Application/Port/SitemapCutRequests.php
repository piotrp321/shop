<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * Asks the worker, off the request, to cut the sitemap again.
 */
interface SitemapCutRequests
{
    /**
     * @param \DateTimeImmutable $requestedAt when the need was seen; a version cut at or after it answers the request
     */
    public function request(\DateTimeImmutable $requestedAt): void;
}
