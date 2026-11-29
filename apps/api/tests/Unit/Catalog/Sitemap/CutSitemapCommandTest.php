<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Command\SitemapCutter;
use App\Catalog\Application\Port\SitemapBoundaries;
use App\Catalog\UI\Console\CutSitemapCommand;
use App\Tests\Support\InMemory\FixedCatalogClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `catalog:sitemap:cut`: it prints the time and the number of the boundaries it published; without the lock it ends with
 * code 0 and a message, without cutting; a failure ends with a code other than 0 and leaves the published version.
 */
final class CutSitemapCommandTest extends TestCase
{
    private const string ID_4 = '00000000-0000-4000-8000-000000000004';
    private const string OLD_ID = '00000000-0000-4000-8000-000000000001';

    private FakeSitemapProductSource $source;
    private InMemorySitemapCuts $cuts;
    private FakeSitemapCutLock $lock;

    protected function setUp(): void
    {
        $this->source = new FakeSitemapProductSource(new SitemapBoundaries([self::ID_4], 6));
        $this->cuts = new InMemorySitemapCuts();
        $this->lock = new FakeSitemapCutLock();
    }

    public function testItPublishesAndPrintsTheCountsAndTheTime(): void
    {
        $tester = $this->tester();

        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertMatchesRegularExpression('/1 boundar(y|ies).*6 products.*\d+(\.\d+)? s/s', $tester->getDisplay());
        self::assertSame([self::ID_4], $this->cuts->versions[3]->boundaries);
    }

    public function testWithoutTheLockItEndsWithCodeZeroAndSaysSoWithoutCutting(): void
    {
        $this->lock->heldByAnother = true;
        $tester = $this->tester();

        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('another cut is running', $tester->getDisplay());
        self::assertSame([], $this->source->cuts);
        self::assertSame([], $this->cuts->versions);
    }

    public function testAFailureEndsWithACodeOtherThanZeroAndLeavesThePublishedVersion(): void
    {
        $this->cuts->seed(3, [self::OLD_ID], 4, new \DateTimeImmutable('2026-11-28T11:00:00+00:00'));
        $this->source->whileCutting = static function (): never {
            throw new \RuntimeException('The connection broke.');
        };
        $tester = $this->tester();

        $exit = $this->executeCatching($tester);

        self::assertNotSame(Command::SUCCESS, $exit);
        self::assertSame([self::OLD_ID], $this->cuts->versions[3]->boundaries);
        self::assertFalse($this->lock->held);
    }

    private function executeCatching(CommandTester $tester): int
    {
        try {
            return $tester->execute([]);
        } catch (\RuntimeException) {
            return Command::FAILURE;
        }
    }

    private function tester(): CommandTester
    {
        $cutter = new SitemapCutter($this->source, $this->cuts, $this->lock, new FixedCatalogClock(), 3);
        $application = new Application();
        $application->addCommand(new CutSitemapCommand($cutter));

        return new CommandTester($application->find('catalog:sitemap:cut'));
    }
}
