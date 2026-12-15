<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Notification;

use App\Backoffice\Application\Notification\NotificationAudience;
use App\Backoffice\Application\Notification\NotificationType;
use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who sees a group notification: whoever has the permission to act on its subject (PermissionCatalog), asked on every
 * request, so a change of the access applies at once.
 */
final readonly class VoterNotificationAudience implements NotificationAudience
{
    /** @var array<string, string> type => permission */
    public const array ATTRIBUTES = [
        NotificationType::ReviewPending->value => PermissionCatalog::CATALOG_REVIEWS_MODERATE,
        NotificationType::ReturnRequestSubmitted->value => PermissionCatalog::RETURNS_DECIDE,
        NotificationType::RefundRequired->value => PermissionCatalog::FINANCE_REFUNDS_MANAGE,
    ];

    public function __construct(private AuthorizationCheckerInterface $authorization)
    {
    }

    /**
     * The group types the current staff member sees.
     *
     * @return list<NotificationType>
     */
    public function groupTypes(): array
    {
        $types = [];
        foreach (self::ATTRIBUTES as $type => $attribute) {
            if ($this->authorization->isGranted($attribute)) {
                $types[] = NotificationType::from($type);
            }
        }

        return $types;
    }
}
