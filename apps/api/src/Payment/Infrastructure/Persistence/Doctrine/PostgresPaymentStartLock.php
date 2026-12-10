<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Port\PaymentStartLock;
use App\Payment\Domain\IdempotencyKey;
use App\Payment\Domain\OrderId;
use Doctrine\DBAL\Connection;

/**
 * Two transaction-level PostgreSQL advisory locks, on the order and on the idempotency key, taken without waiting
 * (pg_try_advisory_xact_lock): held until the transaction of the start ends, also when the process dies. The one
 * statement of Payment outside its records that only locks; the data goes through them. The transaction that holds the
 * locks takes them again. When only the lock of the order is free, the transaction keeps it until its end (the start
 * is refused and rolled back).
 *
 * The two-key form (int, int): the first key is fixed for the locks of the orders and for those of the keys, the
 * second a hash of the order id or of the key, so two orders (or keys) with the same hash share the lock (a 409 for
 * one of them; a retry goes through).
 */
final readonly class PostgresPaymentStartLock implements PaymentStartLock
{
    /**
     * The first key of the two-key advisory locks of the payment starts, chosen for them (Ordering: 0x4F41, 0x4F49, Inventory: "ST", the
     * barriers of the concurrency tests: 0x1A7E, 0x1A7F); the one-key locks never meet the two-key ones.
     */
    public const int LOCK_NAMESPACE = 0x5041; // "PA"
    /** The first key of the locks of the idempotency keys of the starts. */
    public const int KEY_LOCK_NAMESPACE = 0x504B; // "PK"

    public function __construct(private Connection $connection)
    {
    }

    public function tryAcquire(OrderId $orderId, IdempotencyKey $key): bool
    {
        // Outside a transaction the lock would end with its own statement and guard nothing.
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The lock of the payment starts needs the transaction of the start.');
        }

        return $this->tryLock(self::LOCK_NAMESPACE, $orderId->toString()) && $this->tryLock(self::KEY_LOCK_NAMESPACE, $key->toString());
    }

    private function tryLock(int $namespace, string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT pg_try_advisory_xact_lock(CAST(? AS int), CAST(? AS int))',
            [$namespace, self::lockKey($name)],
        );
    }

    private static function lockKey(string $name): int
    {
        $hash = crc32($name);

        return $hash > 0x7FFFFFFF ? $hash - 0x100000000 : $hash;
    }
}
