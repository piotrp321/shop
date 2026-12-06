<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\CancellationReason;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderCancelled;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email "Zamówienie … anulowane" of a cancelled order once (NotificationSender). The text follows the
 * reason of the order: for want of a payment, or by staff (the refund is promised when the order has one). One kind of notification for
 * both: an order is cancelled once.
 * Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendOrderCancelled
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(OrderCancelled $event): void
    {
        $this->notifications->sendOnce($event, NotificationKind::Cancelled, fn (Order $order) => CancellationReason::Staff === $order->cancellationReason()
            ? $this->mailer->sendOrderCancelledByStaff(OrderView::of($order), null !== $order->refund())
            : $this->mailer->sendOrderCancelled(OrderView::of($order)));
    }
}
