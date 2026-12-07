<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Domain\InvoiceIssued;
use App\Ordering\Application\Event\OrderShipped;
use App\Tests\Integration\Ordering\Mail\MailpitInbox;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;

/**
 * The invoice on real infrastructure (the `test_messaging` kernel, F5 and F11): OrderShipped → outbox (Postgres) →
 * RabbitMQ (`notifications`) → IssueInvoiceOnShipment → IssueInvoiceForOrder → InvoiceIssued → outbox → `notifications`
 * → SendInvoice → SMTP of Mailpit. A redelivered event issues nothing more and sends no second email.
 */
final class IssueInvoiceOnShipmentFlowTest extends MessagingKernelTestCase
{
    private MailpitInbox $inbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inbox = new MailpitInbox(\sprintf('invoice-%s@example.test', bin2hex(random_bytes(6))));
    }

    protected function tearDown(): void
    {
        $this->inbox->clear();
        parent::tearDown();
    }

    public function testTheShipmentIssuesOneInvoiceAndEmailsItOnceAlsoWhenDeliveredTwice(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection());
        $this->connection()->executeStatement('UPDATE ordering_order SET email = ? WHERE id = ?', [$this->inbox->recipient, $orderId]);
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");

        $this->publisher()->publish(new OrderShipped($orderId, new \DateTimeImmutable()));
        self::assertSame(2, $this->rows('outbox'), 'one copy for `events` and one for `notifications`');
        // OrderShipped: 2 outbox rows and IssueInvoiceOnShipment; InvoiceIssued: 2 outbox rows and SendInvoice.
        $this->consumeOutboxAndNotifications(6);

        $invoices = InvoicingFixture::invoices($this->connection(), $orderId);
        self::assertCount(1, $invoices);
        \assert(\is_string($invoices[0]['number']) && \is_string($invoices[0]['id']));
        $messages = $this->invoiceEmails(2);
        self::assertCount(1, $messages, 'the email of the shipment and one of the invoice');
        self::assertStringStartsWith('Faktura nr '.$invoices[0]['number'].' do zamówienia ', $messages[0]['subject']);
        self::assertSame([str_replace('/', '-', $invoices[0]['number']).'.pdf application/pdf'], $messages[0]['attachments']);
        self::assertStringContainsString('nie jest fakturą VAT', $messages[0]['text']);
        self::assertSame(0, $this->rows('outbox'));

        $this->transport('notifications')->send(new Envelope(new OrderShipped($orderId, new \DateTimeImmutable()), [new BusNameStamp('event.bus')]));
        $this->transport('notifications')->send(new Envelope(new InvoiceIssued($invoices[0]['id'], $orderId, new \DateTimeImmutable()), [new BusNameStamp('event.bus')]));
        $this->consume('notifications');
        $this->consume('notifications');

        self::assertCount(1, InvoicingFixture::invoices($this->connection(), $orderId));
        self::assertCount(1, $this->invoiceEmails(3), 'the redelivered InvoiceIssued sends nothing');
        self::assertSame(0, $this->inQueue('notifications'));
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * @return list<array{subject: string, from: string, to: list<string>, text: string, attachments: list<string>}>
     */
    private function invoiceEmails(int $await): array
    {
        return array_values(array_filter($this->inbox->awaitMessages($await), static fn (array $message): bool => str_starts_with($message['subject'], 'Faktura')));
    }

    private function consumeOutboxAndNotifications(int $messages): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => ['outbox', 'notifications'], '--limit' => $messages, '--time-limit' => 15, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }
}
