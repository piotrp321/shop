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
    private const array LOST_MESSAGES = [
        'server closed the connection',
        'no connection to the server',
        'connection to server was lost',
        'could not receive data from server',
        'could not send data to server',
        'SSL SYSCALL error',
        'SSL connection has been closed unexpectedly',
    ];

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
            $connection = parent::connect($params);
            $this->reset($connection, $charset);
            $this->logger->warning('A dead persistent database connection was replaced.', ['exception' => $e]);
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
        if (str_starts_with($state, '08') || str_starts_with($state, '57P')) {
            return true;
        }

        // libpq reports a dead socket (closed, reset by the peer, a broken pipe, a TLS session gone) with SQLSTATE HY000,
        // in English while the API process has no LC_MESSAGES of another language (the image sets none).
        foreach (self::LOST_MESSAGES as $message) {
            if (str_contains($e->getMessage(), $message)) {
                return true;
            }
        }

        return false;
    }
}
