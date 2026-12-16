<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The Idempotency-Key of a creation through the panel (docs/features/admin-idempotency/spec.md): the key belongs to the
 * staff member who sent it, names the fingerprint of the request and the object it created. Written in the transaction
 * of the creation. Only defines the schema: AdminCreations writes and reads the rows.
 */
#[ORM\Entity]
#[ORM\Table(name: 'admin_creation_key')]
class AdminCreationKeyRecord
{
    public function __construct(
        /** The `sub` of the staff member. */
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $actorId,
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 100)]
        public readonly string $idempotencyKey,
        /** The SHA-256 in hex of the operation and its request. */
        #[ORM\Column(type: Types::STRING, length: 64)]
        public readonly string $fingerprint,
        #[ORM\Column(type: Types::GUID)]
        public readonly string $resourceId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
