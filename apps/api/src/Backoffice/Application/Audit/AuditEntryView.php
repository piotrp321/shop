<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Audit;

/**
 * An entry of the audit trail as it was recorded (docs/features/audit-log/spec.md, "Wpis"): the names of the actor and
 * of the resource are the ones of the moment of the change.
 */
final readonly class AuditEntryView
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, mixed>|null $summary
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $occurredAt,
        public string $actorType,
        public ?string $actorId,
        public string $actorName,
        public bool $actorSuperAdmin,
        public ?string $permission,
        public ?string $route,
        public ?string $clientIp,
        public ?string $correlationId,
        public string $resourceType,
        public string $resourceId,
        public ?string $resourceLabel,
        public string $action,
        public ?array $before,
        public ?array $after,
        public ?array $summary,
    ) {
    }
}
