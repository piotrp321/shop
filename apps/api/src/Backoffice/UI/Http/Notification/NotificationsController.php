<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use App\Backoffice\Application\Notification\NotificationAudience;
use App\Backoffice\Application\Notification\NotificationInbox;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The bell of the panel (docs/features/staff-profile/spec.md): a member reads and marks only what they see, their own
 * notifications and those of the types the voters let them in (NotificationAudience), from the last 30 days.
 */
final readonly class NotificationsController
{
    public function __construct(private NotificationInbox $inbox, private NotificationAudience $audience)
    {
    }

    #[Route('/api/v1/admin/notifications', name: 'backoffice_notifications', methods: ['GET'])]
    public function list(#[CurrentUser] AuthenticatedStaffMember $staffMember, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] NotificationListQuery $query = new NotificationListQuery()): JsonResponse
    {
        $limit = $query->size() ?? NotificationListQuery::DEFAULT_LIMIT;
        $types = $this->audience->groupTypes();
        $views = $this->inbox->recent($staffMember->id(), $types, $limit + 1, $query->cursor());
        $page = \array_slice($views, 0, $limit);
        $next = \count($views) > $limit ? $page[$limit - 1]->id : null;

        return new JsonResponse(new NotificationListResponse(
            array_map(NotificationResponse::of(...), $page),
            $this->inbox->unread($staffMember->id(), $types),
            $next,
        ));
    }

    #[Route('/api/v1/admin/notifications/unread', name: 'backoffice_notifications_unread', methods: ['GET'])]
    public function unread(#[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        return new JsonResponse(new UnreadNotificationsResponse($this->inbox->unread($staffMember->id(), $this->audience->groupTypes())));
    }

    #[Route('/api/v1/admin/notifications/read-all', name: 'backoffice_notifications_read_all', methods: ['POST'])]
    public function markAllRead(#[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->inbox->markAllRead($staffMember->id());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
