<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Domain\GuestOrderEmailCorrected;
use App\Ordering\Domain\Order;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the new link of a guest order to its corrected address once per correction (NotificationSender;
 * docs/features/order-edit/spec.md, E10). Only the copy of the event in `notifications`.
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendAccessLink
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(GuestOrderEmailCorrected $event): void
    {
        $this->notifications->sendOnceForCorrection($event, fn (Order $order) => $this->mailer->sendAccessLink(OrderView::of($order)));
    }
}
