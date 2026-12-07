<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Ordering\Application\Event\OrderShipped;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;

/**
 * The invoice on real infrastructure (the `test_messaging` kernel, F5): OrderShipped → outbox (Postgres) → RabbitMQ
 * (`notifications`) → IssueInvoiceOnShipment → IssueInvoiceForOrder, and a redelivered event issues nothing more.
 */
final class IssueInvoiceOnShipmentFlowTest extends MessagingKernelTestCase
{
    public function testTheCopyInNotificationsIssuesOneInvoiceAlsoWhenDeliveredTwice(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection());
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");

        $this->publisher()->publish(new OrderShipped($orderId, new \DateTimeImmutable()));
        self::assertSame(2, $this->rows('outbox'), 'one copy for `events` and one for `notifications`');
        $this->consumeOutboxAndNotifications(3);

        self::assertCount(1, InvoicingFixture::invoices($this->connection(), $orderId));
        self::assertSame(1, $this->rows('outbox'), 'InvoiceIssued waits in the outbox');

        $this->transport('notifications')->send(new Envelope(new OrderShipped($orderId, new \DateTimeImmutable()), [new BusNameStamp('event.bus')]));
        $this->consume('notifications');

        self::assertCount(1, InvoicingFixture::invoices($this->connection(), $orderId));
        self::assertSame(0, $this->inQueue('notifications'));
        self::assertSame(0, $this->rows('failed'));
    }

    private function consumeOutboxAndNotifications(int $messages): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => ['outbox', 'notifications'], '--limit' => $messages, '--time-limit' => 10, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }
}
