<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

interface ShopSettingsRepository
{
    /**
     * The settings as stored; the migration creates them, so they always exist.
     */
    public function get(): ShopSettings;

    /**
     * @throws ShopSettingsModifiedConcurrently when the stored version is no longer the one the revision was based on
     */
    public function save(ShopSettings $settings): void;
}
