<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A category suggested while typing; `path` is the slugs from the top-level category joined with `/`.
 */
final readonly class SuggestedCategory
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $path,
    ) {
    }
}
