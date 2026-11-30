<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Timeout;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Psr\Log\LoggerInterface;

/**
 * For a web request (docs/features/api-runtime/spec.md, R1, R2) the connection is a persistent PDO one: the thread of
 * the HTTP server keeps it between requests. A console command and a Messenger worker keep an ordinary connection
 * (they are long processes with one connection, and hold session locks and temporary tables).
 *
 * A session that comes from an earlier request is reset before anything else: a transaction opened by a raw BEGIN
 * (PDO knows its state from the server) is rolled back, then DISCARD ALL drops the settings, session advisory locks,
 * temporary tables, prepared statements and LISTEN, and the charset is set. `charset` is therefore not passed to the
 * PDO driver, which would send SET NAMES before the reset. The limits of {@see DatabaseTimeouts} follow with the first
 * statement. A connection found dead by the reset is opened again once, still persistent, so it serves the next requests
 * of the thread: no statement of the request ran
 * yet, so nothing is repeated. Every other error, and a second failure, is thrown; a statement is never retried.
 */
final class TimeoutDriver extends AbstractDriverMiddleware
{
    public function __construct(
        Driver $wrappedDriver,
        private readonly DatabaseTimeouts $timeouts,
        private readonly bool $web,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($wrappedDriver);
    }

    public function connect(array $params): Connection
    {
        if (!$this->web) {
            return new TimeoutConnection(parent::connect($params), $this->timeouts);
        }

        $charset = $params['charset'] ?? null;
        unset($params['charset']);
        $params['persistent'] = true;

        $connection = parent::connect($params);
        try {
            $this->reset($connection, $charset);
        } catch (Driver\Exception $e) {
            if (!self::lost($e)) {
                throw $e;
            }
            $this->logger->warning('A dead persistent database connection was replaced.', ['exception' => $e]);
            $connection = parent::connect($params);
            $this->reset($connection, $charset);
        }

        return new TimeoutConnection($connection, $this->timeouts);
    }

    private function reset(Connection $connection, mixed $charset): void
    {
        $native = $connection->getNativeConnection();
        if ($native instanceof \PDO && $native->inTransaction()) {
            $connection->exec('ROLLBACK');
        }
        $connection->exec('DISCARD ALL');
        if (\is_string($charset)) {
            $connection->exec("SET NAMES '".$charset."'");
        }
    }

    private static function lost(Driver\Exception $e): bool
    {
        $state = (string) $e->getSQLState();

        return str_starts_with($state, '08') || str_starts_with($state, '57P')
            || str_contains($e->getMessage(), 'server closed the connection')
            || str_contains($e->getMessage(), 'no connection to the server');
    }
}
