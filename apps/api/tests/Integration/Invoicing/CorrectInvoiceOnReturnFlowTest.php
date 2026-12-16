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

    /**
     * Two returns of one order (docs/features/post-sale/spec.md, R3): each gets its own correction of its pieces, and the
     * delivery is corrected only by the last one, which leaves nothing of the order.
     */
    public function testEachOfTwoReturnsGetsItsCorrectionAndOnlyTheLastOneCorrectsTheDelivery(): void
    {
        $orderId = InvoicingFixture::shippedOrder(
            $this->connection(),
            [['quantity' => 2, 'unitGross' => 12_300, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500]],
            [['rateBp' => 2_300, 'gross' => 1_500]],
        );
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        $bus->dispatch(InvoicingFixture::returnOf($this->connection(), $orderId, [0 => 2]));
        $this->consumeOutboxAndNotifications(3);
        // The InvoiceIssued of the two documents are not this test's business.
        $this->connection()->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");
        $bus->dispatch(InvoicingFixture::returnOf($this->connection(), $orderId, [1 => 1]));
        $this->consumeOutboxAndNotifications(3);

        $documents = InvoicingFixture::invoices($this->connection(), $orderId);
        self::assertSame(['VAT', 'KOR', 'KOR'], array_column($documents, 'kind'));
        [$invoice, $first, $last] = $documents;
        /** @var list<array{name: string, quantity: int}> $lines */
        $lines = $invoice['lines'];
        self::assertCount(3, $lines, 'two lines and the delivery');
        self::assertSame([[$lines[0]['name'], -2]], self::namesAndQuantities($first['lines']), 'the first return: its pieces, no delivery');
        self::assertSame([[$lines[1]['name'], -1], [$lines[2]['name'], -1]], self::namesAndQuantities($last['lines']), 'the last return: its piece and the delivery');
        self::assertSame(
            $this->connection()->fetchFirstColumn('SELECT -refund_amount FROM ordering_order_return WHERE order_id = ? ORDER BY sequence', [$orderId]),
            [$first['total_gross'], $last['total_gross']],
            'each correction is the refund of its return',
        );
        self::assertSame(0, array_sum(array_map(static fn (array $document): int => \is_int($document['total_gross']) ? $document['total_gross'] : -1, [$invoice, $first, $last])));
        self::assertSame(0, $this->rows('failed'));
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private static function namesAndQuantities(mixed $lines): array
    {
        \assert(\is_array($lines));

        return array_values(array_map(static fn (mixed $line): array => \is_array($line) ? [$line['name'] ?? null, $line['quantity'] ?? null] : [null, null], $lines));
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
