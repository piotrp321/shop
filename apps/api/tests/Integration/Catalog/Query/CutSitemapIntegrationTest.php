<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Query;

use App\Catalog\Application\Command\CutSitemap;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresSitemapCutLock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Zenstruck\Foundry\Test\Factories;

/**
 * `catalog:sitemap:cut` and the message of the worker on the real database (shop_test, rolled back after each test): both
 * run the same cut under the same advisory lock. The lock is a transaction lock, so inside the DAMA transaction of a test a
 * cut that succeeded keeps it until the test ends (PostgresSitemapCutLockTest proves the release on connections of their own);
 * a cut that failed is rolled back to its savepoint and gives it back, which the tests of the failed write check. The test configuration cuts chunks of 3 products.
 */
final class CutSitemapIntegrationTest extends KernelTestCase
{
    use Factories;

    private Connection $connection;
    private ?Connection $otherSession = null;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager)->save($category);
        $products = new DoctrineProductRepository($entityManager);
        for ($number = 1; $number <= 7; ++$number) {
            $products->save(ProductFactory::createOne([
                'id' => \sprintf('00000000-0000-4000-8000-%012d', $number),
                'slug' => 'product-'.$number,
                'mainCategory' => $category,
            ]), null, null, new \DateTimeImmutable());
        }
    }

    protected function tearDown(): void
    {
        $this->otherSession?->close();
        parent::tearDown();
    }

    public function testTheCommandPublishesTheBoundariesAndPrintsTheCountsAndTheTime(): void
    {
        $tester = $this->command();

        $exit = $tester->execute([]);

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/2 boundaries.*7 products.*\d+(\.\d+)? s/s', $tester->getDisplay());
        $boundaries = $this->connection->fetchOne('SELECT boundaries FROM catalog_sitemap_cut WHERE chunk_size = 3');
        self::assertIsString($boundaries);
        self::assertSame(
            ['00000000-0000-4000-8000-000000000004', '00000000-0000-4000-8000-000000000007'],
            json_decode($boundaries, true, flags: \JSON_THROW_ON_ERROR),
        );
        self::assertSame(7, $this->connection->fetchOne('SELECT product_count FROM catalog_sitemap_cut WHERE chunk_size = 3'));
    }

    public function testWhenAnotherSessionHoldsTheLockTheCommandEndsWithCodeZeroWithoutCutting(): void
    {
        $tester = $this->command();

        $exit = $this->whileAnotherSessionHoldsTheLock(static fn (): int => $tester->execute([]));

        self::assertSame(0, $exit);
        self::assertStringContainsString('another cut is running', $tester->getDisplay());
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'));
    }

    public function testTheCommandCutsAgainOnceTheLockIsFree(): void
    {
        $this->whileAnotherSessionHoldsTheLock(fn (): int => $this->command()->execute([]));

        $exit = $this->command()->execute([]);

        self::assertSame(0, $exit);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'));
    }

    public function testTheMessageOfTheWorkerCutsUnderTheSameLock(): void
    {
        $this->whileAnotherSessionHoldsTheLock(function (): void {
            $this->handle(new CutSitemap(new \DateTimeImmutable()));
            self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'), 'A held lock: no cut.');
        });

        $this->handle(new CutSitemap(new \DateTimeImmutable()));

        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM catalog_sitemap_cut'));
    }

    public function testAFailedWriteOfTheMessageOfTheWorkerLeavesNoAdvisoryLockOnTheConnection(): void
    {
        $this->makeTheWriteOfTheVersionFail();

        try {
            $this->handle(new CutSitemap(new \DateTimeImmutable()));
            self::fail('The failure of the write has to reach the worker.');
        } catch (HandlerFailedException) {
        }

        // The connection of the worker lives on: a lock of the session that survived the rollback would stop every later cut.
        self::assertTrue($this->theLockIsFreeForAnotherSession(), 'The cut failed in the transaction of the bus and left its lock.');
    }

    public function testAFailedWriteOfTheCommandLeavesNoAdvisoryLockOnTheConnection(): void
    {
        $this->makeTheWriteOfTheVersionFail();

        try {
            $this->command()->execute([]);
            self::fail('The failure of the write has to reach the caller.');
        } catch (\Throwable) {
        }

        self::assertTrue($this->theLockIsFreeForAnotherSession(), 'The command failed and left its lock.');
    }

    /**
     * An error of PostgreSQL in the write of the version, as a lost connection or a full disk would be (in the transaction of the
     * test, so it goes with it).
     */
    private function makeTheWriteOfTheVersionFail(): void
    {
        $this->connection->executeStatement("CREATE FUNCTION catalog_sitemap_cut_fails() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''the write of the version failed''; END'");
        $this->connection->executeStatement('CREATE TRIGGER catalog_sitemap_cut_fails BEFORE INSERT OR UPDATE ON catalog_sitemap_cut FOR EACH ROW EXECUTE FUNCTION catalog_sitemap_cut_fails()');
    }

    /**
     * Whether a session other than the one that cut can take the advisory lock of the cut (crc32 of its name; it is taken and
     * given back at once).
     */
    private function theLockIsFreeForAnotherSession(): bool
    {
        $other = $this->otherSession();
        $taken = $other->fetchOne('SELECT pg_try_advisory_lock(:key)', ['key' => crc32('catalog.sitemap_cut')], ['key' => ParameterType::INTEGER]);
        if (true === $taken) {
            $other->fetchOne('SELECT pg_advisory_unlock(:key)', ['key' => crc32('catalog.sitemap_cut')], ['key' => ParameterType::INTEGER]);
        }

        return true === $taken;
    }

    public function testAMessageSentBeforeTheVersionWasCutIsHandledWithoutAnotherCut(): void
    {
        $requestedAt = new \DateTimeImmutable('-1 minute');
        $this->command()->execute([]);
        $cutAt = $this->connection->fetchOne('SELECT cut_at FROM catalog_sitemap_cut WHERE chunk_size = 3');

        $this->handle(new CutSitemap($requestedAt));

        self::assertSame($cutAt, $this->connection->fetchOne('SELECT cut_at FROM catalog_sitemap_cut WHERE chunk_size = 3'));
    }

    private function command(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('catalog:sitemap:cut'));
    }

    private function handle(CutSitemap $message): void
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new Envelope($message, [new ReceivedStamp('jobs')]));
    }

    /**
     * Another session (a process of its own) holds the lock of the cut while the closure runs.
     *
     * @param \Closure(): mixed $inside
     */
    private function whileAnotherSessionHoldsTheLock(\Closure $inside): mixed
    {
        $result = null;
        $held = new PostgresSitemapCutLock($this->otherSession())->runExclusively(static function () use ($inside, &$result): void {
            $result = $inside();
        });
        self::assertTrue($held, 'The other session has to get the lock.');

        return $result;
    }

    private function otherSession(): Connection
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection->getParams();

        return $this->otherSession ??= DriverManager::getConnection($params, new DbalConfiguration());
    }
}
