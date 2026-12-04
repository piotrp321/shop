<?php

declare(strict_types=1);

namespace App\Catalog\Application\Sitemap;

final readonly class SitemapGenerationResult
{
    public function __construct(
        public int $chunks,
        public int $products,
        public int $deleted,
    ) {
    }
}
