<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Shared\Infrastructure\Http\Cache\HttpStorefrontCache;
use App\Tests\Integration\Shared\Cache\HttpDouble;
use App\Tests\Support\InMemory\RecordingMessageBus;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\HttpClient;

/**
 * storefront:cache:purge-all from the kernel's console, with the storefront cache pointed at an HTTP double for
 * Varnish. The test kernel waits no time between the attempts (app.storefront_cache.retry_delay).
 */
final class PurgeAllStorefrontCacheCommandTest extends KernelTestCase
{
    private const string PURGE_SECRET = 'purge-secret-in-test';

    private ?HttpDouble $double = null;

    protected function tearDown(): void
    {
        $this->double?->stop();
        parent::tearDown();
    }

    public function testPurgesTheCatalogAndTheSitemapInVarnish(): void
    {
        $double = $this->double = HttpDouble::start();

        $tester = $this->command($double->url);

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertSame(['catalog sitemap'], array_column(array_column($double->requests(), 'headers'), 'xkey-purge'));
        self::assertStringContainsString('The catalog was purged in Varnish.', $this->display($tester));
    }

    public function testWithPagesPurgesOnlyTheStorePages(): void
    {
        $double = $this->double = HttpDouble::start();

        $tester = $this->command($double->url);

        self::assertSame(0, $tester->execute(['--pages' => true]), $tester->getDisplay());
        self::assertSame(['pages'], array_column(array_column($double->requests(), 'headers'), 'xkey-purge'));
        self::assertStringContainsString('The store pages were purged in Varnish.', $this->display($tester));
    }

    public function testThePurgeIsRetriedUntilItSucceeds(): void
    {
        $double = $this->double = HttpDouble::start(['statuses' => [503, 503, 200]]);

        $tester = $this->command($double->url);

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertCount(3, $double->requests());
        self::assertStringContainsString('Attempt 1 of 5 of the Varnish purge failed', $this->display($tester));
    }

    public function testAVarnishThatKeepsFailingEndsWithTwoAfterTheFifthAttempt(): void
    {
        $double = $this->double = HttpDouble::start(['statuses' => [503]]);

        $tester = $this->command($double->url);

        self::assertSame(2, $tester->execute(['--pages' => true]), $tester->getDisplay());
        self::assertCount(5, $double->requests());
        $display = $this->display($tester);
        self::assertStringContainsString('The storefront cache was not purged: The Varnish purge failed: HTTP 503.', $display);
        self::assertStringNotContainsString(self::PURGE_SECRET, $display);
    }

    private function command(string $varnishUrl): CommandTester
    {
        self::bootKernel();
        self::getContainer()->set(HttpStorefrontCache::class, new HttpStorefrontCache(HttpClient::create(), new RecordingMessageBus(), $varnishUrl, self::PURGE_SECRET, 30_000, 2.0));
        self::assertNotNull(self::$kernel);

        return new CommandTester(new Application(self::$kernel)->find('storefront:cache:purge-all'));
    }

    private function display(CommandTester $tester): string
    {
        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }
}
