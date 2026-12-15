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
use App\Tests\Unit\Ordering\SpyLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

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
        (new ReviseShopSettingsHandler($this->settings, new NullLogger()))($this->revision(1));

        self::assertEquals(
            new ShopSettingsView('Sklep Nowy', '5260250274', 'ul. Krzywa 2', '30-001', 'Kraków', 'PL', false, true, 2),
            (new GetShopSettingsHandler($this->settings))(new GetShopSettings()),
        );
    }

    public function testARevisionBasedOnAnOldVersionIsAConflict(): void
    {
        (new ReviseShopSettingsHandler($this->settings, new NullLogger()))($this->revision(1));

        $this->expectException(ShopSettingsModifiedConcurrently::class);
        (new ReviseShopSettingsHandler($this->settings, new NullLogger()))($this->revision(1));
    }

    public function testAnInvalidValueIsRefusedBeforeTheVersion(): void
    {
        $this->expectException(InvalidShopSettings::class);
        (new ReviseShopSettingsHandler($this->settings, new NullLogger()))(new ReviseShopSettings('staff-1', 7, 'Sklep', '123', 'ul. Prosta 1', '00-001', 'Warszawa', true, false));
    }

    public function testARevisionIsLoggedWithTheActorAndTheChangedFieldsOnly(): void
    {
        $logger = new SpyLogger();
        $handler = new ReviseShopSettingsHandler($this->settings, $logger);

        $handler($this->revision(1));
        $handler($this->revision(2));

        self::assertCount(1, $logger->records, 'A revision that changes nothing is not logged.');
        self::assertSame('shop_settings_revised', $logger->records[0][1]);
        self::assertSame(
            ['actor' => 'staff-1', 'fields' => ['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'ksefEnabled', 'ksefSimulateRejections'], 'version' => 2],
            $logger->records[0][2],
        );
    }

    private function revision(int $version): ReviseShopSettings
    {
        return new ReviseShopSettings('staff-1', $version, 'Sklep Nowy', '526-025-02-74', 'ul. Krzywa 2', '30-001', 'Kraków', false, true);
    }
}
