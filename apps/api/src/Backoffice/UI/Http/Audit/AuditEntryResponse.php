<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Audit;

use App\Backoffice\Application\Audit\AuditEntryView;

final readonly class AuditEntryResponse
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, mixed>|null $summary
     */
    public function __construct(
        public string $id,
        public string $occurredAt,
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
