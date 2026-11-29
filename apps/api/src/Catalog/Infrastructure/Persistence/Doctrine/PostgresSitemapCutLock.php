<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\SitemapCutLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * A transaction-level PostgreSQL advisory lock (`pg_try_advisory_xact_lock`): held until the end of the transaction that took
 * it, a commit or a rollback, so a process that dies or fails releases it, and a failed statement cannot leave it on a
 * connection that lives on (a session-level lock could not be released in an aborted transaction). One key for the cut of
 * the sitemap, whatever the chunk size. The lock, the work and the write of the version are one transaction; inside the
 * transaction of the message bus it is a savepoint, and the lock goes with the outer transaction.
 */
final readonly class PostgresSitemapCutLock implements SitemapCutLock
{
    private const string KEY = 'catalog.sitemap_cut';

    public function __construct(private Connection $connection)
    {
    }

    public function runExclusively(\Closure $work): bool
    {
        return $this->connection->transactional(function () use ($work): bool {
            if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_xact_lock(:key)', ['key' => crc32(self::KEY)], ['key' => ParameterType::INTEGER])) {
                return false;
            }
            $work();

            return true;
        });
    }
}
