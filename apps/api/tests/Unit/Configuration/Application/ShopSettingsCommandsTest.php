<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configuration\Application;

use App\Configuration\Application\Command\ReviseShopSettings;
use App\Configuration\Application\Command\ReviseShopSettingsHandler;
use App\Configuration\Application\Query\GetShopSettings;
use App\Configuration\Application\Query\GetShopSettingsHandler;
use App\Configuration\Application\Query\ShopSettingsView;
use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Tests\Unit\Configuration\InMemoryShopSettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * A revision of the settings and their read (docs/features/invoicing/spec.md, C1): the values first (422), then the
 * version the revision is based on (409).
 */
final class ShopSettingsCommandsTest extends TestCase
{
    private InMemoryShopSettingsRepository $settings;

    protected function setUp(): void
    {
        $this->settings = new InMemoryShopSettingsRepository();
    }

    public function testARevisionIsReadBack(): void
    {
        (new ReviseShopSettingsHandler($this->settings))($this->revision(1));

        self::assertEquals(
            new ShopSettingsView('Sklep Nowy', '5260250274', 'ul. Krzywa 2', '30-001', 'Kraków', 'PL', false, true, 2),
            (new GetShopSettingsHandler($this->settings))(new GetShopSettings()),
        );
    }

    public function testARevisionBasedOnAnOldVersionIsAConflict(): void
    {
        (new ReviseShopSettingsHandler($this->settings))($this->revision(1));

        $this->expectException(ShopSettingsModifiedConcurrently::class);
        (new ReviseShopSettingsHandler($this->settings))($this->revision(1));
    }

    public function testAnInvalidValueIsRefusedBeforeTheVersion(): void
    {
        $this->expectException(InvalidShopSettings::class);
        (new ReviseShopSettingsHandler($this->settings))(new ReviseShopSettings(7, 'Sklep', '123', 'ul. Prosta 1', '00-001', 'Warszawa', true, false));
    }

    public function testARevisionReturnsTheChangedFieldsAndNothingWhenNothingChanged(): void
    {
        $handler = new ReviseShopSettingsHandler($this->settings);

        self::assertSame(
            ['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'ksefEnabled', 'ksefSimulateRejections'],
            $handler($this->revision(1)),
        );
        self::assertSame([], $handler($this->revision(2)));
    }

    private function revision(int $version): ReviseShopSettings
    {
        return new ReviseShopSettings($version, 'Sklep Nowy', '526-025-02-74', 'ul. Krzywa 2', '30-001', 'Kraków', false, true);
    }
}
