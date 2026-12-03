<?php

declare(strict_types=1);

namespace App\Cart\Infrastructure\Persistence\Doctrine;

use App\Cart\Application\Command\PurgeExpiredCarts;
use App\Cart\Application\Port\Clock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Removes at most a batch of carts with an expiry time before the clock's now, the earliest first, with one statement
 * on the connection in the transaction of command.bus, and returns how many it removed. The lines go with their carts
 * (ON DELETE CASCADE).
 *
 * The ids are chosen by expires_at (an index range scan) and locked with FOR UPDATE SKIP LOCKED: commands that change
 * a cart lock its row first and may renew expires_at (touch), so a cart one of them holds is skipped, not waited
 * for. The ids are a MATERIALIZED CTE, so the locking select runs exactly once: as a subquery of the DELETE the
 * planner could run it again (a semi-join rescan), and with SKIP LOCKED each run may pick other rows than LIMIT
 * allows. A cart renewed and committed after the statement began is re-checked by FOR UPDATE against its new version
 * (READ COMMITTED) and left out; the outer condition repeats expires_at as a guard that a renewed cart is never
 * deleted.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class PurgeExpiredCartsHandler
{
    private const string SQL = <<<'SQL'
        WITH batch AS MATERIALIZED (
            SELECT id FROM cart_cart WHERE expires_at < :now ORDER BY expires_at, id LIMIT :limit FOR UPDATE SKIP LOCKED
        )
        DELETE FROM cart_cart c USING batch WHERE c.id = batch.id AND c.expires_at < :now
        SQL;

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    public function __invoke(PurgeExpiredCarts $command): int
    {
        $removed = $this->connection->executeStatement(
            self::SQL,
            ['now' => $this->clock->now(), 'limit' => $command->batchSize],
            ['now' => Types::DATETIMETZ_IMMUTABLE, 'limit' => ParameterType::INTEGER],
        );
        \assert(\is_int($removed));

        return $removed;
    }
}
