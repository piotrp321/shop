<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Port\SitemapCutLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * A session-level PostgreSQL advisory lock: held until released or until the connection ends, so a process that
 * dies releases it. One key for the cut of the sitemap, whatever the chunk size.
 */
final readonly class PostgresSitemapCutLock implements SitemapCutLock
{
    private const string KEY = 'catalog.sitemap_cut';

    public function __construct(private Connection $connection)
    {
    }

    public function tryAcquire(): bool
    {
        return true === $this->connection->fetchOne('SELECT pg_try_advisory_lock(:key)', ['key' => crc32(self::KEY)], ['key' => ParameterType::INTEGER]);
    }

    public function release(): void
    {
        $this->connection->fetchOne('SELECT pg_advisory_unlock(:key)', ['key' => crc32(self::KEY)], ['key' => ParameterType::INTEGER]);
    }
}
