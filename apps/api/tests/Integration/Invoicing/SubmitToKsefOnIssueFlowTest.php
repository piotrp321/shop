<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Domain\InvoiceIssued;
use App\Ordering\Application\Event\OrderShipped;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\BusNameStamp;

/**
 * The sending to KSeF on real infrastructure (the `test_messaging` kernel, F18): InvoiceIssued → outbox → RabbitMQ
 * (`events`) → SubmitToKsefOnIssue → SubmitToKsef (`scheduled`, Postgres) → the fake gateway, and the check of the status
 * waits in `scheduled`. A redelivered InvoiceIssued sends nothing more.
 */
final class SubmitToKsefOnIssueFlowTest extends MessagingKernelTestCase
{
    public function testAnIssuedInvoiceIsSentOnceThroughTheQueues(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection());
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name IN ('outbox', 'scheduled')");
        $this->publisher()->publish(new OrderShipped($orderId, new \DateTimeImmutable()));
        $this->consumeMany(['outbox', 'notifications'], 3);
        $invoiceId = InvoicingFixture::invoices($this->connection(), $orderId)[0]['id'];
        self::assertIsString($invoiceId);
        self::assertSame(2, $this->rows('outbox'), 'InvoiceIssued for events and for notifications (the email)');

        $this->drainEvents(); // the copy of OrderShipped, not under test here
        $this->consumeMany(['outbox'], 2);
        $this->consume('events');
        self::assertSame(1, $this->rows('scheduled'), 'SubmitToKsef');
        $this->consume('scheduled');

        self::assertSame(['ksef_status' => 'pending', 'version' => 2], $this->state($invoiceId));
        self::assertSame(1, $this->rows('scheduled'), 'CheckKsefStatus waits for the end of the processing');

        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'scheduled'");
        $this->transport('events')->send(new Envelope(new InvoiceIssued($invoiceId, $orderId, new \DateTimeImmutable()), [new BusNameStamp('event.bus')]));
        $this->consume('events');
        self::assertSame(1, $this->rows('scheduled'), 'SubmitToKsef again');
        $this->consume('scheduled');

        self::assertSame(['ksef_status' => 'pending', 'version' => 2], $this->state($invoiceId), 'sent once');
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * @param list<string> $receivers
     */
    private function consumeMany(array $receivers, int $messages): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $tester->execute(['receivers' => $receivers, '--limit' => $messages, '--time-limit' => 10, '--sleep' => 0.05]);
        $tester->assertCommandIsSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $invoiceId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT ksef_status, version FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsArray($row);

        return $row;
    }
}
