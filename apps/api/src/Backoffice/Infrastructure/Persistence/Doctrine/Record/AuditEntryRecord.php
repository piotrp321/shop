<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One entry of the audit trail of the staff (docs/features/audit-log/spec.md, "Wpis"). Only defines the schema:
 * DbalAuditTrail writes the rows in the transaction of the operation, DbalAuditEntries reads them. No foreign keys: an
 * entry outlives its actor and its resource. The indexes serve the keyset list by time (and the retention), by
 * resource and by actor.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_audit_entry')]
#[ORM\Index(name: 'backoffice_audit_entry_time_idx', columns: ['occurred_at', 'id'])]
#[ORM\Index(name: 'backoffice_audit_entry_resource_idx', columns: ['resource_type', 'resource_id', 'occurred_at', 'id'])]
#[ORM\Index(name: 'backoffice_audit_entry_actor_idx', columns: ['actor_id', 'occurred_at', 'id'])]
#[ORM\Index(name: 'backoffice_audit_entry_action_idx', columns: ['action', 'occurred_at', 'id'])]
class AuditEntryRecord
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, mixed>|null $summary
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $id,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $occurredAt,
        /** `staff` or `system`. */
        #[ORM\Column(type: Types::STRING, length: 8)]
        public readonly string $actorType,
        /** The `sub` of the staff member; null for the system. */
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        public readonly ?string $actorId,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $actorName,
        #[ORM\Column(type: Types::BOOLEAN)]
        public readonly bool $actorSuperAdmin,
        #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
        public readonly ?string $permission,
        #[ORM\Column(type: Types::STRING, length: 128, nullable: true)]
        public readonly ?string $route,
        #[ORM\Column(type: Types::STRING, length: 45, nullable: true)]
        public readonly ?string $clientIp,
        #[ORM\Column(type: Types::GUID, nullable: true)]
        public readonly ?string $correlationId,
        #[ORM\Column(type: Types::STRING, length: 32)]
        public readonly string $resourceType,
        #[ORM\Column(type: Types::STRING, length: 255)]
        public readonly string $resourceId,
        #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
        public readonly ?string $resourceLabel,
        #[ORM\Column(type: Types::STRING, length: 32)]
        public readonly string $action,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        public readonly ?array $before,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        public readonly ?array $after,
        #[ORM\Column(type: Types::JSONB, nullable: true)]
        public readonly ?array $summary,
    ) {
    }
}
