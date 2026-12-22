<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The version of the category tree shared by every API process: a token that changes whenever the tree changes, so a
 * process that holds a copy of the tree knows whether the copy is still the current one without reading the tree.
 */
interface CategoryTreeVersion
{
    /**
     * @throws \Throwable when the shared store is unavailable (the caller then reads the tree itself)
     */
    public function current(): string;

    /**
     * Makes every copy of the tree stale. Called after a change of the tree is committed and before the stores of the
     * pages are purged, so a page rendered after the purge never reads the old tree.
     *
     * @throws \Throwable when the shared store is unavailable
     */
    public function bump(): void;
}
