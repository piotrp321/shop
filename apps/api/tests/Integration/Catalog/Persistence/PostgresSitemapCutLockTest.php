<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresSearchIndexRebuildLock;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresSitemapCutLock;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The advisory lock of the sitemap cut: one session at a time, across processes, held by a transaction and freed by its end,
 * a commit or a rollback after an error of PostgreSQL. Connections outside the DAMA transaction of the kernel stand for the
 * processes (an advisory lock of one session is always granted to the same session again).
 */
final class PostgresSitemapCutLockTest extends KernelTestCase
{
    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        parent::tearDown();
    }

    public function testASecondSessionDoesNotGetTheLockWhileTheFirstRunsItsWorkAndGetsItAfterwards(): void
    {
        $first = new PostgresSitemapCutLock($this->session());
        $second = new PostgresSitemapCutLock($this->session());
        $secondRan = true;

        $firstRan = $first->runExclusively(static function () use ($second, &$secondRan): void {
            $secondRan = $second->runExclusively(static function (): void {
                self::fail('The work of the second session must not run.');
            });
        });

        self::assertTrue($firstRan);
        self::assertFalse($secondRan, 'The lock is held while the work of the first runs.');
        self::assertTrue($this->runs($second));
    }

    public function testAnErrorOfPostgresqlInTheWorkRollsBackAndFreesTheLockOnTheSameConnection(): void
    {
        $connection = $this->session();
        $lock = new PostgresSitemapCutLock($connection);

        try {
            $lock->runExclusively(static function () use ($connection): void {
                $connection->executeStatement('SELECT 1 / 0');
            });
            self::fail('The error has to reach the caller.');
        } catch (\Throwable) {
        }

        self::assertFalse($connection->isTransactionActive());
        self::assertTrue($this->runs(new PostgresSitemapCutLock($this->session())), 'Another session gets the lock.');
        self::assertTrue($this->runs($lock), 'The connection that failed works on and takes the lock again.');
    }

    public function testAnExceptionOfThePhpCodeInTheWorkFreesTheLockToo(): void
    {
        $lock = new PostgresSitemapCutLock($this->session());

        try {
            $lock->runExclusively(static function (): void {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        self::assertTrue($this->runs(new PostgresSitemapCutLock($this->session())));
    }

    public function testTheLockOfACallerWithATransactionLastsUntilItEndsAndGoesWithARollback(): void
    {
        $worker = $this->session();
        $other = new PostgresSitemapCutLock($this->session());
        $worker->beginTransaction();
        $this->runs(new PostgresSitemapCutLock($worker));

        self::assertFalse($this->runs($other), 'The lock lasts until the transaction of the caller ends.');

        $worker->rollBack();

        self::assertTrue($this->runs($other));
    }

    public function testTheLockIsFreeWhenTheSessionThatHeldItEnds(): void
    {
        $dying = $this->session();
        $other = new PostgresSitemapCutLock($this->session());
        $dying->beginTransaction();
        $this->runs(new PostgresSitemapCutLock($dying));
        self::assertFalse($this->runs($other));

        $dying->close();

        self::assertTrue($this->runs($other));
    }

    public function testItIsNotTheLockOfTheSearchIndexRebuild(): void
    {
        $sitemap = new PostgresSitemapCutLock($this->session());
        $rebuild = new PostgresSearchIndexRebuildLock($this->session(), 'products');
        self::assertTrue($rebuild->tryAcquire());

        self::assertTrue($this->runs($sitemap), 'A rebuild of the index does not stop a cut of the sitemap.');

        $rebuild->release();
    }

    private function runs(PostgresSitemapCutLock $lock): bool
    {
        return $lock->runExclusively(static function (): void {
        });
    }

    private function session(): Connection
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();

        return $this->connections[] = DriverManager::getConnection($params, new DbalConfiguration());
    }
}
