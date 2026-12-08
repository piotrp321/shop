<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\Order;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email "Zamówienie … wysłane" of a shipped order once (NotificationSender).
 * Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendOrderShipped
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(OrderShipped $event): void
    {
        $this->notifications->sendOnce($event, NotificationKind::Shipped, fn (Order $order) => $this->mailer->sendOrderShipped(OrderView::of($order)));
    }
}
