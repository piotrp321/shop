<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\AccessChange;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A change of access. `before` and `after` hold what changed: for a role `name`, `description`, `permissions` (and `memberCount` when deleted); for a staff member `roles` ([{id, name}]) and `permissions`, or `role` ({id, name}) for one role: in `after` when given, in `before` when taken; `totp` (a second factor set) and `totpExempt` for the second factor.')]
final readonly class AccessChangeResponse
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        #[OA\Property(format: 'uuid', description: 'Also the cursor `before` of the next page.')]
        public string $id,
        #[OA\Property(format: 'date-time')]
        public string $occurredAt,
        #[OA\Property(description: 'The id of the staff member who made the change; null for the system.')]
        public ?string $actorId,
        #[OA\Property(description: 'Their name at the time of the change.')]
        public string $actorName,
        #[OA\Property(enum: [AccessChange::ROLE_CREATED, AccessChange::ROLE_CHANGED, AccessChange::ROLE_DELETED, AccessChange::MEMBER_ADDED, AccessChange::MEMBER_REMOVED, AccessChange::ACCESS_CHANGED, AccessChange::ACCOUNT_CREATED, AccessChange::ACCOUNT_UPDATED, AccessChange::ACCOUNT_DEACTIVATED, AccessChange::ACCOUNT_ACTIVATED, AccessChange::INVITATION_SENT, AccessChange::TOTP_RESET, AccessChange::TOTP_EXEMPTION_GRANTED, AccessChange::TOTP_EXEMPTION_REVOKED])]
        public string $action,
        #[OA\Property(type: 'object', nullable: true, additionalProperties: true)]
        public ?array $before,
        #[OA\Property(type: 'object', nullable: true, additionalProperties: true)]
        public ?array $after,
    ) {
    }

    public static function of(AccessChange $change): self
    {
        return new self(
            $change->id,
            $change->occurredAt->format(\DATE_RFC3339),
            $change->actorId,
            $change->actorName,
            $change->action,
            $change->before,
            $change->after,
        );
    }
}
