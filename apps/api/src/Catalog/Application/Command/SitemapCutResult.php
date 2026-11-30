<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

final readonly class SitemapCutResult
{
    public function __construct(
        public SitemapCutStatus $status,
        public int $boundaries = 0,
        public int $products = 0,
    ) {
    }
}
