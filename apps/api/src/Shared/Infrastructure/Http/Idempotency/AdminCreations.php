<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Idempotency;

use App\Shared\Application\Audit\AuditTrail;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The Idempotency-Key of the creations through the panel (docs/features/admin-idempotency/spec.md): the key of the
 * staff member, the object, its audit entry and its outbox events are written in one transaction. The key row is taken
 * first: a request with the same key at the same time waits for the transaction of the first (the primary key) and then
 * reads its result, or creates the object itself when the first was rolled back. A refused creation (422, 409) rolls
 * back the key too, so the form sends the corrected request with the same key.
 *
 * The permission of the route is checked before the call on every request, the replays included.
 */
final readonly class AdminCreations
{
    public function __construct(
        private Connection $connection,
        private AuditTrail $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string                  $operation the operation of the route, part of the fingerprint: one key never serves two operations
     * @param object                  $request   the request body as read (its public fields make the fingerprint)
     * @param \Closure(string): mixed $create    creates the object of the given id through command.bus
     *
     * @throws AdminCreationKeyReused when the key served another request of the staff member
     */
    public function create(string $actorId, string $key, string $operation, object $request, \Closure $create): AdminCreation
    {
        $fingerprint = hash('sha256', $operation."\n".json_encode($request, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION));

        return $this->connection->transactional(function () use ($actorId, $key, $fingerprint, $create): AdminCreation {
            $id = Uuid::v7()->toRfc4122();
            $taken = $this->connection->executeStatement(
                'INSERT INTO admin_creation_key (actor_id, idempotency_key, fingerprint, resource_id, created_at)
                 VALUES (:actor, :key, :fingerprint, :id, :at)
                 ON CONFLICT (actor_id, idempotency_key) DO NOTHING',
                ['actor' => $actorId, 'key' => $key, 'fingerprint' => $fingerprint, 'id' => $id, 'at' => $this->clock->now()],
                ['at' => Types::DATETIMETZ_IMMUTABLE],
            );
            if (1 === $taken) {
                $create($id);

                return new AdminCreation($id, true);
            }

            $row = $this->connection->fetchAssociative(
                'SELECT fingerprint, resource_id FROM admin_creation_key WHERE actor_id = :actor AND idempotency_key = :key',
                ['actor' => $actorId, 'key' => $key],
            ) ?: throw new \LogicException('A key refused by its primary key is stored.');
            if (!\is_string($row['fingerprint']) || !hash_equals($row['fingerprint'], $fingerprint) || !\is_string($row['resource_id'])) {
                throw new AdminCreationKeyReused();
            }
            // The replay changes nothing: no second object and no second audit entry.
            $this->audit->noChange();

            return new AdminCreation($row['resource_id'], false);
        });
    }
}
