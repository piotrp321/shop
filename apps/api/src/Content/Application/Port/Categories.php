<?php

declare(strict_types=1);

namespace App\Content\Application\Port;

/**
 * The category tree of the catalog, the part Content needs: which categories exist and where the category of a slug
 * path is. The adapter calls Catalog.
 */
interface Categories
{
    /**
     * @param list<string> $ids
     *
     * @return list<string> the ids that name no category, in the given order
     */
    public function missing(array $ids): array;

    /**
     * @param list<string> $slugPaths slugs from the root joined with `/`, e.g. `turystyka/biwak`
     *
     * @return array<string, string> the category id by slug path; a path no category has is left out
     */
    public function idsBySlugPath(array $slugPaths): array;
}
