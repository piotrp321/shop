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
 * The advisory lock of the sitemap cut: one session at a time, across processes, freed when its holder lets go or dies.
 * Two connections outside the DAMA transaction of the kernel stand for two processes (an advisory lock of one session
 * is always granted to the same session again).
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

    public function testASecondSessionDoesNotGetTheLockWhileTheFirstHoldsItAndGetsItAfterTheRelease(): void
    {
        $first = new PostgresSitemapCutLock($this->session());
        $second = new PostgresSitemapCutLock($this->session());

        self::assertTrue($first->tryAcquire());
        self::assertFalse($second->tryAcquire());

        $first->release();

        self::assertTrue($second->tryAcquire());
        $second->release();
    }

    public function testTheLockIsFreeWhenTheSessionThatHeldItEnds(): void
    {
        $dying = $this->session();
        self::assertTrue(new PostgresSitemapCutLock($dying)->tryAcquire());
        $other = new PostgresSitemapCutLock($this->session());
        self::assertFalse($other->tryAcquire());

        $dying->close();

        self::assertTrue($other->tryAcquire());
        $other->release();
    }

    public function testItIsNotTheLockOfTheSearchIndexRebuild(): void
    {
        $sitemap = new PostgresSitemapCutLock($this->session());
        $rebuild = new PostgresSearchIndexRebuildLock($this->session(), 'products');
        self::assertTrue($rebuild->tryAcquire());

        self::assertTrue($sitemap->tryAcquire(), 'A rebuild of the index does not stop a cut of the sitemap.');

        $sitemap->release();
        $rebuild->release();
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
