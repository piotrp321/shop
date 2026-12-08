<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine;

use App\Invoicing\Application\Port\InvoiceLocks;
use Doctrine\DBAL\Connection;

/**
 * Transaction-level PostgreSQL advisory locks of the documents (docs/features/invoicing/spec.md, "Blokady"): the order
 * first, then the series in alphabetical order, so two issues form no cycle. The two-key form (int, int): the first key
 * is fixed per namespace, the second the signed crc32 of the key; two keys with the same hash share the lock, which
 * only makes them wait for each other. The numbers themselves are counted through the repository.
 */
final readonly class PostgresInvoiceLocks implements InvoiceLocks
{
    public const int ORDER_NAMESPACE = 0x4946; // "IF"
    public const int SERIES_NAMESPACE = 0x494E; // "IN"

    public function __construct(private Connection $connection)
    {
    }

    public function lockOrder(string $orderId): void
    {
        $this->take(self::ORDER_NAMESPACE, $orderId);
    }

    public function lockSeries(array $series): void
    {
        $series = array_values(array_unique($series));
        sort($series, \SORT_STRING);
        foreach ($series as $one) {
            $this->take(self::SERIES_NAMESPACE, $one);
        }
    }

    private function take(int $namespace, string $key): void
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The locks of the documents need the transaction of the issue.');
        }
        $hash = crc32($key);
        $this->connection->executeStatement('SELECT pg_advisory_xact_lock(CAST(? AS int), CAST(? AS int))', [$namespace, $hash > 0x7FFFFFFF ? $hash - 0x100000000 : $hash]);
    }
}
