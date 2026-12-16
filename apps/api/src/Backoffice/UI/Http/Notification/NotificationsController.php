<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use App\Backoffice\Application\Notification\NotificationAudience;
use App\Backoffice\Application\Notification\NotificationInbox;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listStaffNotifications',
        summary: 'Notifications of the staff member',
        description: 'The notifications the staff member sees, newest first: their own (the end of their exports and imports) and those of the types their permissions let them act on (a review to moderate: `catalog.reviews.moderate`; a return or complaint request: `returns.decide`; a refund to make: `finance.refunds.manage`), from the last 30 days. Pages of `limit` (10 by default) follow `next`.',
        tags: ['Staff'],
        responses: [
            new OA\Response(response: 200, description: 'A page of notifications.', content: new OA\JsonContent(ref: new Model(type: NotificationListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The member has no permission and is no superadmin (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'countUnreadStaffNotifications',
        summary: 'Unread counter of the bell',
        description: 'The unread notifications the staff member sees, up to 100; the panel asks every 60 s while its tab is visible.',
        tags: ['Staff'],
        responses: [
            new OA\Response(response: 200, description: 'The counter.', content: new OA\JsonContent(ref: new Model(type: UnreadNotificationsResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The member has no permission and is no superadmin (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function unread(#[CurrentUser] AuthenticatedStaffMember $staffMember): JsonResponse
    {
        return new JsonResponse(new UnreadNotificationsResponse($this->inbox->unread($staffMember->id(), $this->audience->groupTypes())));
    }

    #[Route('/api/v1/admin/notifications/read-all', name: 'backoffice_notifications_read_all', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'markAllStaffNotificationsRead',
        summary: 'Mark all notifications as read',
        description: 'Marks every notification committed before this moment, including those of a type the staff member gains later; one written by a transaction still running stays unread.',
        tags: ['Staff'],
        responses: [
            new OA\Response(response: 204, description: 'Marked.'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The member has no permission and is no superadmin (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function markAllRead(#[CurrentUser] AuthenticatedStaffMember $staffMember): Response
    {
        $this->inbox->markAllRead($staffMember->id());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
