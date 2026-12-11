<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestRejected;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the email of the rejection of a return or complaint request with its reason, once per request (NotificationSender; docs/features/post-sale/spec.md,
 * D9). Only the copy of the event in `notifications` (docs/features/async-indexing/spec.md, D14).
 */
#[AsMessageHandler(bus: 'event.bus', fromTransport: 'notifications')]
final readonly class SendReturnRequestRejected
{
    public function __construct(
        private NotificationSender $notifications,
        private OrderStatusMailer $mailer,
    ) {
    }

    public function __invoke(ReturnRequestRejected $event): void
    {
        $this->notifications->sendOnceForRequest($event, NotificationKind::RequestRejected, function (Order $order, ReturnRequest $request): void {
            $this->mailer->sendReturnRequestRejected(OrderView::of($order), ReturnRequestView::of($request, $order->number()->toString()));
        });
    }
}
