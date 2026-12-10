<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Ordering\Application\Event\OrderReturned;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;

/**
 * The correction on real infrastructure (the `test_messaging` kernel, F9): Ordering's return → OrderReturned in the
 * outbox (Postgres) → RabbitMQ (`notifications`) → CorrectInvoiceOnReturn → CorrectInvoiceForReturn. The return comes
 * before any shipment's handler, so the order gets its invoice and the correction; a redelivered event adds nothing.
 */
final class CorrectInvoiceOnReturnFlowTest extends MessagingKernelTestCase
{
    public function testTheCopyInNotificationsGivesTheInvoiceAndOneCorrectionAlsoWhenDeliveredTwice(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection());
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        $bus->dispatch(InvoicingFixture::returnOf($this->connection(), $orderId));
        self::assertSame(2, $this->rows('outbox'), 'one copy for `events` and one for `notifications`');
        $this->consumeOutboxAndNotifications(3);

        self::assertSame(['VAT', 'KOR'], array_column(InvoicingFixture::invoices($this->connection(), $orderId), 'kind'));
        self::assertSame(4, $this->rows('outbox'), 'InvoiceIssued of both documents waits in the outbox for events and notifications');

        $this->transport('notifications')->send(new Envelope(new OrderReturned($orderId, $this->returnIdOf($orderId), new \DateTimeImmutable()), [new BusNameStamp('event.bus')]));
        $this->consume('notifications');

        self::assertCount(2, InvoicingFixture::invoices($this->connection(), $orderId));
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

    private function returnIdOf(string $orderId): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]);
        \assert(\is_string($id));

        return $id;
    }
}
