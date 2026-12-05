<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * Removes all catalog data: the catalog tables, the pending outbox events, the stored originals and the search
 * index. Only for local seeding and tests.
 */
interface CatalogReset
{
    /**
     * @param bool $keepOriginals leaves the stored originals in place (the generator of demo data uploads the files of
     *                            its photo pool once and keeps them: the keys are content hashes)
     */
    public function reset(bool $keepOriginals = false): void;
}
