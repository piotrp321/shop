<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

/**
 * One entry of the history of access (docs/features/staff-rbac/spec.md, "Model").
 */
final readonly class AccessChange
{
    public const string ROLE = 'role';
    public const string STAFF = 'staff';

    public const string ROLE_CREATED = 'role_created';
    public const string ROLE_CHANGED = 'role_changed';
    public const string ROLE_DELETED = 'role_deleted';
    public const string MEMBER_ADDED = 'member_added';
    public const string MEMBER_REMOVED = 'member_removed';
    public const string ACCESS_CHANGED = 'access_changed';
    public const string ACCOUNT_CREATED = 'account_created';
    public const string ACCOUNT_UPDATED = 'account_updated';
    public const string ACCOUNT_DEACTIVATED = 'account_deactivated';
    public const string ACCOUNT_ACTIVATED = 'account_activated';
    public const string INVITATION_SENT = 'invitation_sent';

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $occurredAt,
        public string $actorId,
        public string $actorName,
        public string $subjectType,
        public string $subjectId,
        public string $action,
        public ?array $before,
        public ?array $after,
    ) {
    }
}
