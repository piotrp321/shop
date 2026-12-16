<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Event\OrderPlaced;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Domain\GuestOrderEmailCorrected;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderPaid;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\OrderReturn;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestNotFound;
use App\Ordering\Domain\ReturnRequestRejected;
use App\Ordering\Domain\ReturnRequestRepository;
use App\Ordering\Domain\ReturnRequestSubmitted;
use App\Shared\Application\Notification\NotificationLedger;
use App\Shared\Application\Notification\OnceSender;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends the email of an event of an order once (OnceSender over ordering_order_notification), for the email handlers
 * of the events: read the order the event names, then claim, send and mark. The event carries only the id; no command
 * and no transaction is around the mail transport, and the order and its version stay as they are.
 *
 * An order whose personal data the retention removed (Contact::isAnonymized; docs/features/privacy/spec.md) has no
 * address: its event sends nothing and claims nothing. The ledgers (config/services.yaml): ordering.notification_ledger
 * by order, ordering.return_notification_ledger by return (an order has many returns, each with its email),
 * ordering.return_request_notification_ledger by request, ordering.access_link_notification_ledger by correction of
 * the address of a guest order.
 */
final readonly class NotificationSender
{
    private OnceSender $once;
    private OnceSender $onceByReturn;

    private OnceSender $onceByRequest;

    private OnceSender $onceByCorrection;

    public function __construct(
        private OrderRepository $orders,
        private ReturnRequestRepository $requests,
        NotificationLedger $notifications,
        NotificationLedger $returnNotifications,
        NotificationLedger $requestNotifications,
        NotificationLedger $accessLinkNotifications,
        private Clock $clock,
    ) {
        $this->once = new OnceSender($notifications);
        $this->onceByReturn = new OnceSender($returnNotifications);
        $this->onceByRequest = new OnceSender($requestNotifications);
        $this->onceByCorrection = new OnceSender($accessLinkNotifications);
    }

    /**
     * @param \Closure(Order): void $send sends the email of the order; a failure of the mail transport is thrown
     *
     * @throws UnrecoverableMessageHandlingException the order does not exist; the message goes to `failed`
     * @throws RecoverableMessageHandlingException   another handler holds the sending; retried after its lease
     * @throws \Throwable                            what $send threw; the claim is released and Messenger retries
     */
    public function sendOnce(OrderPlaced|OrderPaid|OrderCancelled|OrderShipped $event, NotificationKind $kind, \Closure $send): void
    {
        $order = $this->order($event);
        if ($order->contact()->isAnonymized()) {
            return;
        }
        $this->once->send($order->id()->toString(), $kind->value, $this->clock->now(...), static fn () => $send($order));
    }

    /**
     * The email of the return the event names, once per return.
     *
     * @param \Closure(Order, OrderReturn): void $send sends the email; a failure of the mail transport is thrown
     *
     * @throws UnrecoverableMessageHandlingException the order or its return does not exist; the message goes to `failed`
     * @throws RecoverableMessageHandlingException   another handler holds the sending; retried after its lease
     * @throws \Throwable                            what $send threw; the claim is released and Messenger retries
     */
    public function sendOnceForReturn(OrderReturned $event, \Closure $send): void
    {
        $order = $this->order($event);
        $return = $order->returnOf(OrderReturnId::fromString($event->returnId))
            ?? throw new UnrecoverableMessageHandlingException(\sprintf('Return "%s" of order "%s" does not exist.', $event->returnId, $event->orderId));
        if ($order->contact()->isAnonymized()) {
            return;
        }
        $this->onceByReturn->send($return->id()->toString(), NotificationKind::ReturnReceived->value, $this->clock->now(...), static fn () => $send($order, $return));
    }

    /**
     * The email of the request the event names (its receipt or its rejection), once per request and kind.
     *
     * @param \Closure(Order, ReturnRequest): void $send sends the email; a failure of the mail transport is thrown
     *
     * @throws UnrecoverableMessageHandlingException the order or the request does not exist; the message goes to `failed`
     * @throws RecoverableMessageHandlingException   another handler holds the sending; retried after its lease
     * @throws \Throwable                            what $send threw; the claim is released and Messenger retries
     */
    public function sendOnceForRequest(ReturnRequestSubmitted|ReturnRequestRejected $event, NotificationKind $kind, \Closure $send): void
    {
        $order = $this->order($event);
        try {
            $request = $this->requests->get(ReturnRequestId::fromString($event->requestId));
        } catch (ReturnRequestNotFound $e) {
            throw new UnrecoverableMessageHandlingException(\sprintf('Return request "%s" of order "%s" does not exist.', $event->requestId, $event->orderId), previous: $e);
        }
        if ($order->contact()->isAnonymized()) {
            return;
        }
        $this->onceByRequest->send($request->id()->toString(), $kind->value, $this->clock->now(...), static fn () => $send($order, $request));
    }

    /**
     * The new link of a guest order after a correction of its address, once per correction (so a later correction
     * sends it again). It goes to the address and with the token the order has when it is sent: of two corrections in
     * a row, both emails carry the last ones, never an old address or a token that no longer opens the order.
     *
     * @param \Closure(Order): void $send sends the email; a failure of the mail transport is thrown
     *
     * @throws UnrecoverableMessageHandlingException the order does not exist; the message goes to `failed`
     * @throws RecoverableMessageHandlingException   another handler holds the sending; retried after its lease
     * @throws \Throwable                            what $send threw; the claim is released and Messenger retries
     */
    public function sendOnceForCorrection(GuestOrderEmailCorrected $event, \Closure $send): void
    {
        $order = $this->order($event);
        if ($order->contact()->isAnonymized()) {
            return;
        }
        $this->onceByCorrection->send($event->orderId.'/'.$event->position, NotificationKind::AccessLink->value, $this->clock->now(...), static fn () => $send($order));
    }

    /**
     * @throws UnrecoverableMessageHandlingException
     */
    private function order(GuestOrderEmailCorrected|OrderPlaced|OrderPaid|OrderCancelled|OrderShipped|OrderReturned|ReturnRequestSubmitted|ReturnRequestRejected $event): Order
    {
        try {
            return $this->orders->get(OrderId::fromString($event->orderId));
        } catch (OrderNotFound $e) {
            // An order is never deleted, only the demo seed removes them: an event whose order is gone is not
            // something a retry fixes. Nothing is claimed for it.
            throw new UnrecoverableMessageHandlingException(\sprintf('Order "%s" from %s does not exist.', $event->orderId, $event::class), previous: $e);
        }
    }
}
