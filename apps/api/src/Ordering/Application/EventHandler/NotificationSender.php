<?php

declare(strict_types=1);

namespace App\Ordering\Application\EventHandler;

use App\Ordering\Application\Event\OrderPlaced;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\NotificationKind;
use App\Ordering\Application\Port\OrderNotifications;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderPaid;
use App\Ordering\Domain\OrderRepository;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends the email of an event of an order at most once at a time and never again once it went out, for the email
 * handlers of the events (outside a transaction; every step of OrderNotifications takes effect at once): read the
 * order the event names, claim the sending, send, mark it sent. The event carries only the id; no command and no
 * transaction is around the mail transport, and the order and its version stay as they are.
 *
 * A sending another handler holds is retried one second after the end of its lease, however many times that takes
 * (a held claim is no failure of the message): by then the holder has marked the email sent, released the claim or
 * died and let the lease expire. A failed sending releases the claim and the failure goes on to the retries of the
 * transport. A handler that dies between sending and marking makes the next one send again after the lease.
 *
 * An order whose personal data the retention removed (Contact::isAnonymized; docs/features/privacy/spec.md) has no
 * address: its event sends nothing and claims nothing.
 */
final readonly class NotificationSender
{
    public function __construct(
        private OrderRepository $orders,
        private OrderNotifications $notifications,
        private Clock $clock,
    ) {
    }

    /**
     * @param \Closure(Order): void $send sends the email of the order; a failure of the mail transport is thrown
     *
     * @throws UnrecoverableMessageHandlingException the order does not exist; the message goes to `failed`
     * @throws RecoverableMessageHandlingException   another handler holds the sending; retried after its lease
     * @throws \Throwable                            what $send threw; the claim is released and Messenger retries
     */
    public function sendOnce(OrderPlaced|OrderPaid|OrderCancelled|OrderShipped|OrderReturned $event, NotificationKind $kind, \Closure $send): void
    {
        try {
            $order = $this->orders->get(OrderId::fromString($event->orderId));
        } catch (OrderNotFound $e) {
            // An order is never deleted, only the demo seed removes them: an event whose order is gone is not
            // something a retry fixes. Nothing is claimed for it.
            throw new UnrecoverableMessageHandlingException(\sprintf('Order "%s" from %s does not exist.', $event->orderId, $event::class), previous: $e);
        }
        if ($order->contact()->isAnonymized()) {
            return;
        }
        $orderId = $order->id();
        $now = $this->clock->now();
        $claim = $this->notifications->claim($orderId, $kind, $now);
        if ($claim->isAlreadySent()) {
            return;
        }
        $heldUntil = $claim->heldUntil();
        if (null !== $heldUntil) {
            throw new RecoverableMessageHandlingException(\sprintf('The %s email of order "%s" is being sent by another handler until %s.', $kind->value, $orderId->toString(), $heldUntil->format(\DATE_ATOM)), retryDelay: self::delayUntilAfter($heldUntil, $now));
        }

        try {
            $send($order);
        } catch (\Throwable $failure) {
            $this->notifications->release($orderId, $kind);

            throw $failure;
        }
        $this->notifications->markSent($orderId, $kind, $this->clock->now());
    }

    /**
     * Milliseconds from $now to one second after $until.
     */
    private static function delayUntilAfter(\DateTimeImmutable $until, \DateTimeImmutable $now): int
    {
        $microseconds = ((int) $until->format('U') - (int) $now->format('U') + 1) * 1_000_000
            + (int) $until->format('u') - (int) $now->format('u');

        return max(0, intdiv($microseconds + 999, 1000));
    }
}
