<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\Order;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email "Zamówienie … wróciło do nas" of a returned order once (NotificationSender).
 * Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendReturnReceived
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(OrderReturned $event): void
    {
        $this->notifications->sendOnce($event, NotificationKind::ReturnReceived, fn (Order $order) => $this->mailer->sendReturnReceived(OrderView::of($order)));
    }
}
