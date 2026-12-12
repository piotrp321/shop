<?php

declare(strict_types=1);

namespace App\Content\Domain;

interface InfoPageRepository
{
    /**
     * The page as stored now, or null (a page the seed has not created is no page).
     */
    public function find(InfoPageSlug $slug): ?InfoPage;

    /**
     * Every stored page, in the order of InfoPageSlug.
     *
     * @return list<InfoPage>
     */
    public function all(): array;

    /**
     * @throws ContentModifiedConcurrently when the stored version is not the one the page was read with
     */
    public function save(InfoPage $page): void;
}
