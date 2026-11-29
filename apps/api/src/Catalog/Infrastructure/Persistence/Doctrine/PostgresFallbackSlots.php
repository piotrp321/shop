<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\ProductListBusy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The places of the fallback of the product list to the database (docs/features/admin-queries/spec.md, D14): at most
 * {@see SLOTS} queries at once for the whole API, whatever the number of its processes, held as session-level PostgreSQL
 * advisory locks (`pg_try_advisory_lock(namespace, slot)`), one per place, so no new service is needed. A place is never
 * waited for: with none free the work is refused ({@see ProductListBusy}), because the list is asked for when the index
 * is already failing, and a queue of slow queries would take the database down as well.
 *
 * The place is given back in a `finally`, so a failing query (a statement cancelled by the time limit of the request
 * included) gives it back. When even that cannot be done (the connection is gone) the lock goes with the session.
 */
final readonly class PostgresFallbackSlots
{
    public const int SLOTS = 2;
    public const int LOCK_NAMESPACE = 0x5046; // "PF"

    public function __construct(private Connection $connection, private int $slots = self::SLOTS)
    {
        if ($slots < 1) {
            throw new \InvalidArgumentException('There must be at least one place.');
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws ProductListBusy when every place is taken; the work did not run
     */
    public function run(\Closure $work): mixed
    {
        $slot = $this->take();

        try {
            return $work();
        } finally {
            $this->giveBack($slot);
        }
    }

    /**
     * @throws ProductListBusy
     */
    private function take(): int
    {
        for ($slot = 1; $slot <= $this->slots; ++$slot) {
            if (true === $this->connection->fetchOne(
                'SELECT pg_try_advisory_lock(:namespace, :slot)',
                ['namespace' => self::LOCK_NAMESPACE, 'slot' => $slot],
                ['namespace' => ParameterType::INTEGER, 'slot' => ParameterType::INTEGER],
            )) {
                return $slot;
            }
        }

        throw new ProductListBusy();
    }

    private function giveBack(int $slot): void
    {
        try {
            $this->connection->fetchOne(
                'SELECT pg_advisory_unlock(:namespace, :slot)',
                ['namespace' => self::LOCK_NAMESPACE, 'slot' => $slot],
                ['namespace' => ParameterType::INTEGER, 'slot' => ParameterType::INTEGER],
            );
        } catch (\Throwable) {
            // A failure here must not hide the failure of the work. The connection is unusable, and the lock ends with its session.
        }
    }
}
