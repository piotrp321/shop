<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Mail;

use App\Ordering\Application\Port\OrderStatusMailer;
use App\Ordering\Application\View\OrderView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Tests\Support\Monotonic;

/**
 * After the email went out, and before the handler marks it sent, waits until $until says so (polled every 10 ms),
 * at most $timeoutSeconds: e.g. until a concurrent delivery of the same event has tried to claim the sending.
 */
final readonly class WaitingOrderStatusMailer implements OrderStatusMailer
{
    /**
     * @param \Closure(): bool $until
     */
    public function __construct(private OrderStatusMailer $inner, private \Closure $until, private float $timeoutSeconds)
    {
    }

    public function sendPaymentReceived(OrderView $order): void
    {
        $this->inner->sendPaymentReceived($order);
        $this->wait();
    }

    public function sendOrderCancelled(OrderView $order): void
    {
        $this->inner->sendOrderCancelled($order);
        $this->wait();
    }

    public function sendOrderCancelledByStaff(OrderView $order, bool $refundDue): void
    {
        $this->inner->sendOrderCancelledByStaff($order, $refundDue);
        $this->wait();
    }

    public function sendOrderShipped(OrderView $order): void
    {
        $this->inner->sendOrderShipped($order);
        $this->wait();
    }

    public function sendReturnReceived(OrderView $order, array $quantities): void
    {
        $this->inner->sendReturnReceived($order, $quantities);
        $this->wait();
    }

    public function sendReturnRequestReceived(OrderView $order, ReturnRequestView $request): void
    {
        $this->inner->sendReturnRequestReceived($order, $request);
        $this->wait();
    }

    public function sendReturnRequestRejected(OrderView $order, ReturnRequestView $request): void
    {
        $this->inner->sendReturnRequestRejected($order, $request);
        $this->wait();
    }

    public function sendAccessLink(OrderView $order): void
    {
        $this->inner->sendAccessLink($order);
        $this->wait();
    }

    private function wait(): void
    {
        $deadline = Monotonic::seconds() + $this->timeoutSeconds;
        while (!($this->until)() && Monotonic::seconds() < $deadline) {
            usleep(10_000);
        }
    }
}
