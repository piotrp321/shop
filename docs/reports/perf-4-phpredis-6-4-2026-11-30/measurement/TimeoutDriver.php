<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Timeout;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * PERF-4 PROTOTYPE (outside the repository): with persistent PDO connections the session a request gets may come from
 * an earlier request of the thread. Before anything else the session is reset (DISCARD ALL: settings, session advisory
 * locks, temporary tables, prepared statements, LISTEN), and a connection that turns out dead on this first statement
 * is opened again once: no statement of the request ran yet, so nothing is repeated.
 */
final class TimeoutDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $wrappedDriver, private readonly DatabaseTimeouts $timeouts)
    {
        parent::__construct($wrappedDriver);
    }

    public function connect(array $params): Connection
    {
        // The PDO PgSQL driver sends SET NAMES right after connecting; on a dead persistent connection that statement
        // would fail outside the reset below, so the charset is set here after the reset.
        $charset = $params['charset'] ?? null;
        unset($params['charset']);
        $connection = parent::connect($params);
        try {
            $connection->exec('DISCARD ALL');
        } catch (Driver\Exception $e) {
            if (!self::lost($e)) {
                throw $e;
            }
            error_log('perf4-proto: dead persistent connection replaced: '.$e->getMessage());
            $connection = parent::connect($params);
            $connection->exec('DISCARD ALL');
        }
        if (null !== $charset) {
            $connection->exec("SET NAMES '".$charset."'");
        }

        return new TimeoutConnection($connection, $this->timeouts);
    }

    private static function lost(Driver\Exception $e): bool
    {
        $state = (string) $e->getSQLState();

        return str_starts_with($state, '08') || str_starts_with($state, '57P')
            || str_contains($e->getMessage(), 'server closed the connection')
            || str_contains($e->getMessage(), 'no connection to the server');
    }
}
