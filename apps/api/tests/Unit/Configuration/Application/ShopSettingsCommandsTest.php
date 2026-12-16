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
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Configuration\InMemoryShopSettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * A revision of the settings and their read (docs/features/invoicing/spec.md, C1): the values first (422), then the
 * version the revision is based on (409).
 */
final class ShopSettingsCommandsTest extends TestCase
{
    private InMemoryShopSettingsRepository $settings;
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->settings = new InMemoryShopSettingsRepository();
        $this->audit = new RecordingAuditTrail();
    }

    public function testARevisionIsReadBack(): void
    {
        (new ReviseShopSettingsHandler($this->settings, $this->audit))($this->revision(1));

        self::assertEquals(
            new ShopSettingsView('Sklep Nowy', '5260250274', 'ul. Krzywa 2', '30-001', 'Kraków', 'PL', false, true, 2),
            (new GetShopSettingsHandler($this->settings))(new GetShopSettings()),
        );
    }

    public function testARevisionBasedOnAnOldVersionIsAConflict(): void
    {
        (new ReviseShopSettingsHandler($this->settings, $this->audit))($this->revision(1));

        $this->expectException(ShopSettingsModifiedConcurrently::class);
        (new ReviseShopSettingsHandler($this->settings, $this->audit))($this->revision(1));
    }

    public function testAnInvalidValueIsRefusedBeforeTheVersion(): void
    {
        $this->expectException(InvalidShopSettings::class);
        (new ReviseShopSettingsHandler($this->settings, $this->audit))(new ReviseShopSettings(7, 'Sklep', '123', 'ul. Prosta 1', '00-001', 'Warszawa', true, false));
    }

    public function testARevisionReturnsTheChangedFieldsAndNothingWhenNothingChanged(): void
    {
        $handler = new ReviseShopSettingsHandler($this->settings, $this->audit);

        self::assertSame(
            ['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'ksefEnabled', 'ksefSimulateRejections'],
            $handler($this->revision(1)),
        );
        self::assertSame([], $handler($this->revision(2)));
        self::assertCount(1, $this->audit->changes);
        self::assertSame('shop_settings', $this->audit->changes[0]->resource->type);
        self::assertSame('updated', $this->audit->changes[0]->action);
        self::assertSame(['ksefEnabled' => true, 'ksefSimulateRejections' => false], array_intersect_key($this->audit->changes[0]->writtenBefore() ?? [], ['ksefEnabled' => 0, 'ksefSimulateRejections' => 0]));
        self::assertSame(1, $this->audit->noChanges);
    }

    private function revision(int $version): ReviseShopSettings
    {
        return new ReviseShopSettings($version, 'Sklep Nowy', '526-025-02-74', 'ul. Krzywa 2', '30-001', 'Kraków', false, true);
    }
}
