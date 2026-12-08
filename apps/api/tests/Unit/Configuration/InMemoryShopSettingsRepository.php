<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configuration;

use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettings;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Configuration\Domain\ShopSettingsRepository;

/**
 * The settings in memory, saved by value: a save based on a version other than the stored one fails like the
 * versioned UPDATE.
 */
final class InMemoryShopSettingsRepository implements ShopSettingsRepository
{
    private ShopSettings $stored;

    public function __construct()
    {
        $this->stored = ShopSettings::reconstitute(SellerDetails::of('Sklep Demo', '1234563218', 'ul. Prosta 1', '00-001', 'Warszawa'), new KsefSettings(true, false), 1);
    }

    public function get(): ShopSettings
    {
        return clone $this->stored;
    }

    public function save(ShopSettings $settings): void
    {
        if ($settings->version() !== $this->stored->version() + 1) {
            throw new ShopSettingsModifiedConcurrently();
        }
        $this->stored = clone $settings;
    }
}
