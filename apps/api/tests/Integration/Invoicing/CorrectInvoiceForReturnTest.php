<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The correction of a return through command.bus on shop_test, rolled back after each test (F9): the returned pieces
 * registered by Ordering's own command, then a KOR of the current invoice with the reason, the returned lines, the sum
 * minus the refund to the grosz and the VAT by rate after D7; the rules of the documents of an order with the invoice
 * after a correction of its buyer. The return before the shipment and a repeat: CorrectInvoiceOnReturnFlowTest and
 * InvoiceNumberingConcurrencyTest.
 */
final class CorrectInvoiceForReturnTest extends KernelTestCase
{
    private const array LINES = [['quantity' => 2, 'unitGross' => 12_300, 'rateBp' => 2_300, 'discount' => 500], ['quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500]];
    private const array DELIVERY = [['rateBp' => 2_300, 'gross' => 1_500], ['rateBp' => 500, 'gross' => 499]];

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

    public function testAnOrderNotReturnedOrUnknownGetsNothing(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);

        $this->dispatch(new CorrectInvoiceForReturn($orderId));
        $this->dispatch(new CorrectInvoiceForReturn('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60'));
        $this->dispatch(new CorrectInvoiceForReturn('not-a-uuid'));

        self::assertSame([], InvoicingFixture::invoices($connection, $orderId));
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
        return OrderingFixture::count($this->connection(), 'SELECT CAST(COALESCE(SUM(refund_amount), 0) AS bigint) FROM ordering_order_return WHERE order_id = ?', [$orderId]);
    }

    private function dispatch(object $command): void
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch($command);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
