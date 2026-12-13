<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Notification;

use App\Backoffice\Application\Notification\NotificationAudience;
use App\Backoffice\Application\Notification\NotificationType;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who sees a group notification: whoever the voter of its subject lets act on it. The attributes are the ones of the
 * voters of the owners (their names only), so the rule of the roles stays in one place and a change of roles applies
 * at once.
 */
final readonly class VoterNotificationAudience implements NotificationAudience
{
    /** @var array<string, string> type => attribute of the owner's voter */
    public const array ATTRIBUTES = [
        NotificationType::ReviewPending->value => 'MODERATE_REVIEWS',
        NotificationType::ReturnRequestSubmitted->value => 'DECIDE_RETURN_REQUEST',
        NotificationType::RefundRequired->value => 'MANAGE_PAYMENT_REFUNDS',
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
