<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Persistence;

use App\Shared\Infrastructure\Persistence\Timeout\DatabaseTimeouts;
use App\Shared\Infrastructure\Persistence\Timeout\TimeoutMiddleware;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\After;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * PERF-4 (docs/features/api-runtime/spec.md, R2, P4, P3b): two connects of a persistent connection in one process get the
 * same session, and nothing the first left on it is visible in the second; a connection killed on the server between
 * two connects is replaced once. Real connections, outside the DAMA transaction, with the web mode forced.
 */
final class PersistentConnectionResetTest extends KernelTestCase
{
    /** @var list<Connection> */
    private array $connections = [];
    private Connection $control;
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->control = $this->connect(web: false);
    }

    #[After]
    protected function closeTheConnections(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    public function testTheSecondConnectReusesTheSessionButSeesNothingTheFirstLeft(): void
    {
        $first = $this->connect();
        $pid = $first->fetchOne('SELECT pg_backend_pid()');
        $first->executeStatement("SET application_name = 'leaked'");
        $first->fetchOne('SELECT pg_advisory_lock(7001, 1)');
        $first->executeStatement('CREATE TEMP TABLE leaked_table (id int)');
        $first->close();

        $second = $this->connect();

        self::assertSame($pid, $second->fetchOne('SELECT pg_backend_pid()'), 'the connection is persistent');
        self::assertSame('', $second->fetchOne("SELECT current_setting('application_name')"));
        self::assertSame(0, (int) $second->fetchOne("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"));
        self::assertNull($second->fetchOne("SELECT to_regclass('pg_temp.leaked_table')"));
    }

    public function testATransactionOpenedByARawBeginIsNotContinued(): void
    {
        $first = $this->connect();
        $pid = $first->fetchOne('SELECT pg_backend_pid()');
        $first->executeStatement('BEGIN');
        $first->executeStatement('CREATE TEMP TABLE in_a_transaction (id int)');
        $first->close();

        $second = $this->connect();

        self::assertSame($pid, $second->fetchOne('SELECT pg_backend_pid()'));
        self::assertFalse((bool) $second->fetchOne('SELECT pg_current_xact_id_if_assigned() IS NOT NULL'));
        self::assertNull($second->fetchOne("SELECT to_regclass('pg_temp.in_a_transaction')"), 'the transaction was rolled back');
        self::assertSame('0', (string) $second->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE pid = pg_backend_pid() AND state = 'idle in transaction'"));
    }

    public function testTheCharsetAndTheLimitsAreSetAfterTheReset(): void
    {
        $this->connect()->fetchOne('SELECT 1');
        $second = $this->connect();

        self::assertSame('UTF8', $second->fetchOne('SHOW client_encoding'));
        self::assertSame('1s', $second->fetchOne('SHOW statement_timeout'));
    }

    public function testAConnectionKilledOnTheServerIsReplacedOnceWithAWarning(): void
    {
        $first = $this->connect();
        $pid = $first->fetchOne('SELECT pg_backend_pid()');
        $first->close();
        self::assertTrue((bool) $this->control->fetchOne('SELECT pg_terminate_backend(?)', [$pid]));
        usleep(200_000);

        $second = $this->connect();

        $newPid = $second->fetchOne('SELECT pg_backend_pid()');
        self::assertIsInt($newPid);
        self::assertNotSame($pid, $newPid);
        self::assertSame(['warning'], $this->logged);
        self::assertSame('UTF8', $second->fetchOne('SHOW client_encoding'));
    }

    public function testAnOrdinaryConnectionIsNotPersistent(): void
    {
        $first = $this->connect(web: false);
        $pid = $first->fetchOne('SELECT pg_backend_pid()');
        $first->close();

        self::assertNotSame($pid, $this->connect(web: false)->fetchOne('SELECT pg_backend_pid()'));
    }

    private function connect(bool $web = true): Connection
    {
        $timeouts = new DatabaseTimeouts(
            [
                DatabaseTimeouts::CONSOLE => ['statement' => 0, 'idle_in_transaction' => 0, 'lock' => 0],
                DatabaseTimeouts::HTTP => ['statement' => 1, 'idle_in_transaction' => 1, 'lock' => 0],
                DatabaseTimeouts::HTTP_LONG => ['statement' => 4, 'idle_in_transaction' => 1, 'lock' => 0],
                DatabaseTimeouts::WORKER => ['statement' => 2, 'idle_in_transaction' => 2, 'lock' => 0],
                DatabaseTimeouts::MIGRATION => ['statement' => 0, 'idle_in_transaction' => 0, 'lock' => 1],
            ],
            [],
            [],
        );
        $timeouts->startRequest('some_route');
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string, charset?: string} $params */
        $params = $kernelConnection->getParams();
        $params['charset'] = 'utf8';
        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<string> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = (string) $level;
            }
        };
        $configuration = new DbalConfiguration();
        $configuration->setMiddlewares([new TimeoutMiddleware($timeouts, $web, $logger)]);

        return $this->connections[] = DriverManager::getConnection($params, $configuration);
    }
}
