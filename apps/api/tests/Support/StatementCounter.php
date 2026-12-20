<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * DBAL middleware (tagged doctrine.middleware in the test environment) that counts SQL statements sent to the
 * database, so tests can assert that an operation issues a constant number of queries. count() and writes() count
 * the statements prepared or sent (prepare, query, exec): a prepared statement executed many times (the ORM inserts
 * the rows of one class with one) counts once. executions() counts the round trips: every execute of a prepared
 * statement, and every query and exec.
 */
final class StatementCounter implements Middleware
{
    // Static because DAMA keeps one physical connection across tests, while every test boots a new container
    // (and so a new middleware instance); tests compare counts taken before and after an operation.
    private static int $count = 0;
    private static int $writes = 0;
    private static int $executions = 0;
    /** @var list<string>|null the statements since record(), null when not recording */
    private static ?array $recorded = null;

    public function count(): int
    {
        return self::$count;
    }

    /**
     * Statements that modify data (INSERT, UPDATE, DELETE), counted the same way as count().
     */
    public function writes(): int
    {
        return self::$writes;
    }

    /**
     * Statements executed (every execute of a prepared statement, every query and exec): the round trips to the
     * database.
     */
    public function executions(): int
    {
        return self::$executions;
    }

    /**
     * Keeps the text of every statement from now on until recorded().
     */
    public function record(): void
    {
        self::$recorded = [];
    }

    /**
     * The statements since record(), in their order; recording stops.
     *
     * @return list<string>
     */
    public function recorded(): array
    {
        $recorded = self::$recorded ?? [];
        self::$recorded = null;

        return $recorded;
    }

    public function wrap(Driver $driver): Driver
    {
        $counter = $this;

        return new class($driver, $counter) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly StatementCounter $counter)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): Connection
            {
                return new class(parent::connect($params), $this->counter) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly StatementCounter $counter)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $this->counter->increment($sql);

                        return new class(parent::prepare($sql)) extends AbstractStatementMiddleware {
                            public function execute(): Result
                            {
                                StatementCounter::executed();

                                return parent::execute();
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        $this->counter->increment($sql);
                        StatementCounter::executed();

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        $this->counter->increment($sql);
                        StatementCounter::executed();

                        return parent::exec($sql);
                    }
                };
            }
        };
    }

    public static function executed(): void
    {
        ++self::$executions;
    }

    public function increment(string $sql = ''): void
    {
        ++self::$count;
        if (null !== self::$recorded) {
            self::$recorded[] = $sql;
        }
        if (1 === preg_match('/^\\s*(INSERT|UPDATE|DELETE)\\b/i', $sql)) {
            ++self::$writes;
        }
    }
}
