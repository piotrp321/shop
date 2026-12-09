<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The categories of slug paths as the export of products writes them, e.g. `odziez/koszulki`. The result maps a path
 * to the id of its category; a path no category has is left out.
 */
final readonly class GetCategoryIdsBySlugPaths
{
    /**
     * @param list<string> $paths
     */
    public function __construct(public array $paths)
    {
    }
}
