<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Notification;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The newest notifications the staff member sees, with the unread counter.')]
final readonly class NotificationListResponse
{
    /**
     * @param list<NotificationResponse> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: NotificationResponse::class)))]
        public array $items,
        #[OA\Property(description: 'Unread notifications, up to 100 (the panel shows "99+" above 99).', minimum: 0, maximum: 100)]
        public int $unread,
        #[OA\Property(description: 'The `before` of the next page, null on the last one.', format: 'uuid', nullable: true)]
        public ?string $next,
    ) {
    }
}
