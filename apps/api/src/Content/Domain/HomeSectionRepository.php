<?php

declare(strict_types=1);

namespace App\Content\Domain;

interface HomeSectionRepository
{
    /**
     * The section as stored now, or null; an id that is no UUID names no section.
     */
    public function find(string $id): ?HomeSection;

    /**
     * Every section by position, then by id (at most HomeSection::MAX).
     *
     * @return list<HomeSection>
     */
    public function all(): array;

    /**
     * The number of home sections, taken under a transaction lock: creations are serialized, so the limit holds under concurrent
     * requests. Needs the transaction of the command.
     */
    public function count(): int;

    /**
     * @throws ContentModifiedConcurrently when the stored version is not the one the section was read with
     */
    public function save(HomeSection $section): void;

    /**
     * Deletes the section (a plain DELETE), checked against the stored version.
     *
     * @throws ContentModifiedConcurrently when the stored version is not the one the section was read with, or the section is gone
     */
    public function delete(HomeSection $section): void;
}
