<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderConfirmationMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\Order;
use App\Ordering\Application\Event\OrderPlaced;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the confirmation email of a placed order once (NotificationSender).
 * Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendOrderConfirmation
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderConfirmationMailer $mailer,
    ) {
    }

    public function __invoke(OrderPlaced $event): void
    {
        $this->notifications->sendOnce($event, NotificationKind::Confirmation, fn (Order $order) => $this->mailer->send(OrderView::of($order)));
    }
}
