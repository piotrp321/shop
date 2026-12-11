<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderReturn;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email of a registered return once per return (NotificationSender): "Zamówienie … wróciło do nas" when the
 * return brought back the whole order, else the pieces that came back.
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
        $this->notifications->sendOnceForReturn($event, fn (Order $order, OrderReturn $return) => $this->mailer->sendReturnReceived(OrderView::of($order), $return->quantities()));
    }
}
