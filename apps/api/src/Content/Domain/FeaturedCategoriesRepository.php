<?php

declare(strict_types=1);

namespace App\Content\Domain;

interface FeaturedCategoriesRepository
{
    /**
     * The list as stored now; without one an empty list at version 0.
     */
    public function get(): FeaturedCategories;

    /**
     * Writes the first list (version 1) or a replaced one (written at its version, checked against the stored one).
     *
     * @throws ContentModifiedConcurrently when the stored version is not the one the list was read with, also when two
     *                                     first lists are written at once
     */
    public function save(FeaturedCategories $categories): void;
}
