<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * Cuts the sitemap chunks again and publishes the new version (docs/features/admin-queries/spec.md, "Granice mapy
 * strony"). Routed to the Doctrine transport `jobs`; sent when no version is published and when a chunk of the
 * published version has outgrown the row limit. A version cut at or after $requestedAt already answers it.
 */
final readonly class CutSitemap
{
    public function __construct(public \DateTimeImmutable $requestedAt)
    {
    }
}
