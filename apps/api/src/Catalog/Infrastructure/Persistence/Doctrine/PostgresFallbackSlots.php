<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Application\Query\ProductListBusy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The places of the fallback of the product list to the database (docs/features/admin-queries/spec.md, D14): at most
 * {@see SLOTS} queries at once for the whole API, whatever the number of its processes, held as transaction-level
 * PostgreSQL advisory locks (`pg_try_advisory_xact_lock(namespace, slot)`), one per place, so no new service is needed.
 * A place is never waited for: with none free the work is refused ({@see ProductListBusy}), because the list is asked
 * for when the index is already failing, and a queue of slow queries would take the database down as well.
 *
 * The work runs in the transaction that holds the place, and the place goes with its end: a commit, a rollback after a
 * failing query (a statement cancelled by the time limit of the request included), a rollback by PDO or the loss of the
 * connection. No code has to run for it, which matters with the persistent connection of an HTTP request
 * (docs/features/api-runtime/spec.md, R3): a fatal error would leave a session-level lock on the connection of the thread
 * for as long as the process lives. Inside an outer transaction the place is held until the outer one ends.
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
        return $this->connection->transactional(function () use ($work): mixed {
            $this->take();

            return $work();
        });
    }

    /**
     * @throws ProductListBusy
     */
    private function take(): void
    {
        for ($slot = 1; $slot <= $this->slots; ++$slot) {
            if (true === $this->connection->fetchOne(
                'SELECT pg_try_advisory_xact_lock(:namespace, :slot)',
                ['namespace' => self::LOCK_NAMESPACE, 'slot' => $slot],
                ['namespace' => ParameterType::INTEGER, 'slot' => ParameterType::INTEGER],
            )) {
                return;
            }
        }

        throw new ProductListBusy();
    }
}
