<?php

declare(strict_types=1);

namespace App\Content\Domain;

interface BannerRepository
{
    /**
     * The banner as stored now (never as an earlier read of the same unit of work saw it), or null; an id that is no
     * UUID names no banner.
     */
    public function find(string $id): ?Banner;

    /**
     * Every banner by position, then by id (at most Banner::MAX).
     *
     * @return list<Banner>
     */
    public function all(): array;

    /**
     * The number of banners, taken under a transaction lock: creations are serialized, so the limit holds under concurrent
     * requests. Needs the transaction of the command.
     */
    public function count(): int;

    /**
     * Writes a new banner (version 1) or a revised one (written at its version, checked against the stored one).
     *
     * @throws ContentModifiedConcurrently when the stored version is not the one the banner was read with
     */
    public function save(Banner $banner): void;

    /**
     * Deletes the banner (a plain DELETE), checked against the stored version.
     *
     * @throws ContentModifiedConcurrently when the stored version is not the one the banner was read with, or the banner is gone
     */
    public function delete(Banner $banner): void;
}
