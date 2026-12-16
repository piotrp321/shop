<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'An entry of the audit trail (docs/features/audit-log/spec.md). `before` and `after` hold only the changed fields of the resource; a personal field of a customer is `{"changed": true}`, never its value. `summary` is the result of a bulk operation (counts), `null` for others.')]
final readonly class AuditEntryResponse
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, mixed>|null $summary
     */
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(format: 'date-time')]
        public string $occurredAt,
        #[OA\Property(enum: ['staff', 'system'], description: '`system` for a change of a job of the shop, not of a staff member.')]
        public string $actorType,
        #[OA\Property(description: 'The id of the staff member; null for the system. Also of a deleted account.')]
        public ?string $actorId,
        #[OA\Property(description: 'The name of the actor at the time of the change.')]
        public string $actorName,
        #[OA\Property(description: 'Whether the actor was a superadministrator.')]
        public bool $actorSuperAdmin,
        #[OA\Property(description: 'The permission of the operation; null for the system.')]
        public ?string $permission,
        #[OA\Property(description: 'The name of the route of the request; null for the system.')]
        public ?string $route,
        #[OA\Property(description: 'The address of the staff member; null for the system.')]
        public ?string $clientIp,
        #[OA\Property(format: 'uuid', description: 'The correlation id of the request, as in the logs.')]
        public ?string $correlationId,
        #[OA\Property(example: 'promotion')]
        public string $resourceType,
        public string $resourceId,
        #[OA\Property(description: 'The name of the resource at the time of the change.')]
        public ?string $resourceLabel,
        #[OA\Property(example: 'updated')]
        public string $action,
        #[OA\Property(type: 'object', nullable: true, additionalProperties: true)]
        public ?array $before,
        #[OA\Property(type: 'object', nullable: true, additionalProperties: true)]
        public ?array $after,
        #[OA\Property(type: 'object', nullable: true, additionalProperties: true)]
        public ?array $summary,
    ) {
    }

    public static function of(AuditEntryView $entry): self
    {
        return new self(
            $entry->id,
            $entry->occurredAt->format(\DATE_RFC3339),
            $entry->actorType,
            $entry->actorId,
            $entry->actorName,
            $entry->actorSuperAdmin,
            $entry->permission,
            $entry->route,
            $entry->clientIp,
            $entry->correlationId,
            $entry->resourceType,
            $entry->resourceId,
            $entry->resourceLabel,
            $entry->action,
            $entry->before,
            $entry->after,
            $entry->summary,
        );
    }
}
