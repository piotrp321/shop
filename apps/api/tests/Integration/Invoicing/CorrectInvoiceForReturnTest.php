<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceNumber;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The correction of a return through command.bus on shop_test, rolled back after each test (F9): the returned pieces
 * registered by Ordering's own command, then a KOR of the current invoice with the reason, the returned lines, the sum
 * minus the refund to the grosz and the VAT by rate after D7; the rules of the documents of an order with the return
 * before the shipment, a repeat and the invoice after a correction of its buyer.
 */
final class CorrectInvoiceForReturnTest extends KernelTestCase
{
    private const array LINES = [['quantity' => 2, 'unitGross' => 12_300, 'rateBp' => 2_300, 'discount' => 500], ['quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500]];
    private const array DELIVERY = [['rateBp' => 2_300, 'gross' => 1_500], ['rateBp' => 500, 'gross' => 499]];

    public function testAPartialReturnGivesACorrectionOfTheReturnedPiecesEqualToMinusTheRefund(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, self::LINES, self::DELIVERY);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId, [0 => 1]));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));

        [$invoice, $correction] = InvoicingFixture::invoices($connection, $orderId);
        $series = InvoiceNumber::seriesOf(InvoiceKind::Correction, new \DateTimeImmutable());
        self::assertSame('KOR', $correction['kind']);
        self::assertSame('return', $correction['correction_kind']);
        self::assertSame('Zwrot towaru', $correction['correction_reason']);
        self::assertSame($series, $correction['series']);
        self::assertIsInt($correction['sequence']);
        self::assertSame(InvoiceNumber::of($series, $correction['sequence'])->toString(), $correction['number']);
        self::assertSame($invoice['id'], $correction['corrected_invoice_id']);
        self::assertSame($invoice['buyer'], $correction['buyer']);
        self::assertSame($invoice['sale_date'], $correction['sale_date']);
        // One of two pieces of 24 100 after the code: 12 050; the delivery stays, as not everything came back.
        self::assertEquals([['name' => 'Produkt 1, Standard', 'quantity' => -1, 'unitGross' => 12_300, 'rateBp' => 2_300, 'discount' => -250, 'gross' => -12_050]], $correction['lines']);
        // 23 %: 25 600 (VAT 4 787) before, 13 550 (VAT 2 534) after.
        self::assertEquals([['rateBp' => 2_300, 'gross' => -12_050, 'net' => -9_797, 'vat' => -2_253]], $correction['rates']);
        self::assertSame([-12_050, -9_797, -2_253], [$correction['total_gross'], $correction['total_net'], $correction['total_vat']]);
        self::assertSame(-$this->refund($orderId), $correction['total_gross']);
        self::assertSame('waiting', $correction['ksef_status'], 'the invoice has no KSeF number yet');
        self::assertSame(2, $connection->fetchOne('SELECT version FROM invoicing_invoice WHERE id = ?', [$invoice['id']]));
        self::assertSame(2, $this->issuedEvents($orderId));
    }

    public function testAFullReturnCorrectsEveryLineWithTheDeliveryDownToZero(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, self::LINES, self::DELIVERY);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));

        [$invoice, $correction] = InvoicingFixture::invoices($connection, $orderId);
        /** @var list<array{name: string, quantity: int, unitGross: int, rateBp: int, discount: int, gross: int}> $lines */
        $lines = $invoice['lines'];
        self::assertEquals(array_map(static fn (array $line): array => ['quantity' => -$line['quantity'], 'discount' => -$line['discount'], 'gross' => -$line['gross']] + $line, $lines), $correction['lines']);
        /** @var list<array<string, int>> $rates */
        $rates = $invoice['rates'];
        self::assertEqualsCanonicalizing(array_map(static fn (array $rate): array => ['rateBp' => $rate['rateBp'], 'gross' => -$rate['gross'], 'net' => -$rate['net'], 'vat' => -$rate['vat']], $rates), $correction['rates']);
        self::assertSame(-$this->refund($orderId), $correction['total_gross']);
        self::assertSame(OrderingFixture::count($connection, 'SELECT total_gross FROM ordering_order WHERE id = ?', [$orderId]), $this->refund($orderId));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function eventOrders(): iterable
    {
        yield 'the shipment handled first' => [true];
        yield 'the return handled before the shipment' => [false];
    }

    #[DataProvider('eventOrders')]
    public function testBothOrdersOfTheEventsGiveOneInvoiceAndOneCorrection(bool $shipmentFirst): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, self::LINES, self::DELIVERY);
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId, [1 => 1]));

        $commands = [new IssueInvoiceForOrder($orderId), new CorrectInvoiceForReturn($orderId)];
        foreach ($shipmentFirst ? $commands : array_reverse($commands) as $command) {
            $this->dispatch($command);
        }

        $documents = InvoicingFixture::invoices($connection, $orderId);
        self::assertSame(['VAT', 'KOR'], array_column($documents, 'kind'));
        self::assertSame(OrderingFixture::count($connection, 'SELECT total_gross FROM ordering_order WHERE id = ?', [$orderId]), $documents[0]['total_gross']);
        self::assertSame($documents[0]['id'], $documents[1]['corrected_invoice_id']);
        self::assertSame(-2_100, $documents[1]['total_gross']);
        self::assertSame(-$this->refund($orderId), $documents[1]['total_gross']);
        self::assertSame(2, $this->issuedEvents($orderId));
    }

    public function testARepeatCorrectsNothingMore(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));
        $this->dispatch(new CorrectInvoiceForReturn(strtoupper($orderId)));

        self::assertSame(['VAT', 'KOR'], array_column(InvoicingFixture::invoices($connection, $orderId), 'kind'));
        self::assertSame(2, $this->issuedEvents($orderId));
    }

    public function testAnOrderNotReturnedOrUnknownGetsNothing(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);

        $this->dispatch(new CorrectInvoiceForReturn($orderId));
        $this->dispatch(new CorrectInvoiceForReturn('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60'));
        $this->dispatch(new CorrectInvoiceForReturn('not-a-uuid'));

        self::assertSame([], InvoicingFixture::invoices($connection, $orderId));
    }

    public function testAnOrderWithRemovedPersonalDataGetsItsCorrectionWithoutABuyerOrEmail(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection, personalDataRemoved: true);
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));

        $correction = InvoicingFixture::invoices($connection, $orderId)[1];
        self::assertIsArray($correction['buyer']);
        self::assertSame('removed', $correction['buyer']['type'] ?? null);
        self::assertTrue($correction['personal_data_removed']);
        self::assertNull($correction['buyer_email']);
    }

    public function testTheCorrectionGoesToTheBuyerOfTheLastCorrectionOfTheData(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $invoiceId = $connection->fetchOne('SELECT id FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
        self::assertIsString($invoiceId);
        $this->dispatch(new CorrectInvoiceBuyer($invoiceId, 1, 'person', 'Jan Nowak', null, 'Krótka 3', '00-950', 'Warszawa'));
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));

        $documents = InvoicingFixture::invoices($connection, $orderId);
        self::assertSame(['VAT', 'KOR', 'KOR'], array_column($documents, 'kind'));
        self::assertSame('return', $documents[2]['correction_kind']);
        self::assertSame($invoiceId, $documents[2]['corrected_invoice_id']);
        self::assertIsArray($documents[2]['buyer']);
        self::assertSame('Jan Nowak', $documents[2]['buyer']['name'] ?? null);
    }

    public function testTheNewInvoiceAfterAChangeOfTheNipIsTheOneCorrected(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $invoiceId = $connection->fetchOne('SELECT id FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
        self::assertIsString($invoiceId);
        $this->dispatch(new CorrectInvoiceBuyer($invoiceId, 1, 'company', 'Firma', '5260250274', 'Długa 2', '00-951', 'Kraków'));
        $this->dispatch(InvoicingFixture::returnOf($connection, $orderId));

        $this->dispatch(new CorrectInvoiceForReturn($orderId));

        $documents = InvoicingFixture::invoices($connection, $orderId);
        self::assertSame(['zero', 'return'], [$documents[1]['correction_kind'], $documents[3]['correction_kind']]);
        self::assertSame($documents[2]['id'], $documents[3]['corrected_invoice_id']);
        self::assertSame('5260250274', $documents[3]['buyer_nip']);
    }

    private function refund(string $orderId): int
    {
        return OrderingFixture::count($this->connection(), 'SELECT refund_amount FROM ordering_order WHERE id = ?', [$orderId]);
    }

    private function dispatch(object $command): void
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch($command);
    }

    /**
     * The documents InvoiceIssued of the order announced in the outbox (in memory in the test kernel); each event is
     * stored there once for `events` and once for `notifications`.
     */
    private function issuedEvents(string $orderId): int
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        \assert($outbox instanceof InMemoryTransport);
        $ids = [];
        foreach ($outbox->getSent() as $envelope) {
            $event = $envelope->getMessage();
            if ($event instanceof InvoiceIssued && $event->orderId === $orderId) {
                $ids[$event->invoiceId] = true;
            }
        }

        return \count($ids);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
