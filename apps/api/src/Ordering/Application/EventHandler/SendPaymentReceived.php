<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderPaid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email "Płatność przyjęta" of a paid order once (NotificationSender).
 * Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendPaymentReceived
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(OrderPaid $event): void
    {
        $this->notifications->sendOnce($event, NotificationKind::PaymentReceived, fn (Order $order) => $this->mailer->sendPaymentReceived(OrderView::of($order)));
    }
}
