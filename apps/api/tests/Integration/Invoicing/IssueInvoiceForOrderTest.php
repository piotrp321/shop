<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing;

use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Domain\InvoiceIssued;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceNumber;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The invoice of a shipped order through command.bus on shop_test, rolled back after each test (F5): the copies of the
 * seller, the buyer, the lines and the sums, the number of the series of the month, InvoiceIssued in the outbox, and
 * nothing more on a repeat.
 */
final class IssueInvoiceForOrderTest extends KernelTestCase
{
    public function testAShippedOrderGetsOneInvoiceWithItsCopiesAndNumber(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder(
            $connection,
            lines: [['quantity' => 2, 'unitGross' => 12_300, 'rateBp' => 2_300, 'discount' => 500], ['quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500]],
            delivery: [['rateBp' => 2_300, 'gross' => 1_500], ['rateBp' => 500, 'gross' => 499]],
            billingDetails: '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}',
            customerId: 'kc-invoice-1',
            shippedAt: '2026-11-06 23:30:00+00',
        );

        $this->issue($orderId);

        $invoices = InvoicingFixture::invoices($connection, $orderId);
        self::assertCount(1, $invoices);
        $invoice = $invoices[0];
        $series = InvoiceNumber::seriesOf(InvoiceKind::Vat, new \DateTimeImmutable());
        self::assertSame('VAT', $invoice['kind']);
        self::assertSame($series, $invoice['series']);
        self::assertIsInt($invoice['sequence']);
        self::assertSame(InvoiceNumber::of($series, $invoice['sequence'])->toString(), $invoice['number']);
        self::assertSame('2026-11-07', $invoice['sale_date'], 'the day of the shipment in Warsaw');
        self::assertEquals(['name' => 'Sklep Demo sp. z o.o.', 'nip' => '1234563218', 'street' => 'ul. Przykładowa 1', 'postalCode' => '00-001', 'city' => 'Warszawa', 'country' => 'PL'], $invoice['seller']);
        self::assertEquals(['type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '5260250274', 'street' => 'Długa 2', 'postalCode' => '00-951', 'city' => 'Kraków', 'country' => 'PL'], $invoice['buyer']);
        self::assertSame('5260250274', $invoice['buyer_nip']);
        self::assertSame('jan@example.com', $invoice['buyer_email']);
        self::assertSame('kc-invoice-1', $invoice['customer_id']);
        self::assertEquals([
            ['name' => 'Produkt 1, Standard', 'quantity' => 2, 'unitGross' => 12_300, 'rateBp' => 2_300, 'discount' => 500, 'gross' => 24_100],
            ['name' => 'Produkt 2, Standard', 'quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500, 'discount' => 0, 'gross' => 2_100],
            ['name' => 'Dostawa: Kurier testowy', 'quantity' => 1, 'unitGross' => 1_500, 'rateBp' => 2_300, 'discount' => 0, 'gross' => 1_500],
            ['name' => 'Dostawa: Kurier testowy', 'quantity' => 1, 'unitGross' => 499, 'rateBp' => 500, 'discount' => 0, 'gross' => 499],
        ], $invoice['lines']);
        self::assertEqualsCanonicalizing([
            ['rateBp' => 2_300, 'gross' => 25_600, 'net' => 20_813, 'vat' => 4_787],
            ['rateBp' => 500, 'gross' => 2_599, 'net' => 2_475, 'vat' => 124],
        ], $invoice['rates']);
        self::assertSame([28_199, 23_288, 4_911], [$invoice['total_gross'], $invoice['total_net'], $invoice['total_vat']]);
        self::assertSame(OrderingFixture::count($connection, 'SELECT total_gross FROM ordering_order WHERE id = ?', [$orderId]), $invoice['total_gross']);
        self::assertSame('queued', $invoice['ksef_status']);
        self::assertFalse($invoice['personal_data_removed']);
        self::assertSame(1, $this->issuedEvents($orderId));
    }

    public function testARepeatIssuesNothingMore(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection());

        $this->issue($orderId);
        $this->issue($orderId);

        self::assertCount(1, InvoicingFixture::invoices($this->connection(), $orderId));
        self::assertSame(1, $this->issuedEvents($orderId));
    }

    public function testAnOrderNotShippedOrUnknownGetsNothing(): void
    {
        $connection = $this->connection();
        $orderId = InvoicingFixture::shippedOrder($connection);
        $connection->executeStatement("UPDATE ordering_order SET status = 'paid', shipped_at = NULL WHERE id = ?", [$orderId]);

        $this->issue($orderId);
        $this->issue('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60');

        self::assertSame([], InvoicingFixture::invoices($connection, $orderId));
    }

    public function testAnOrderWithRemovedPersonalDataGetsAnInvoiceWithoutABuyerOrEmail(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection(), personalDataRemoved: true);

        $this->issue($orderId);

        $invoice = InvoicingFixture::invoices($this->connection(), $orderId)[0];
        self::assertEquals(['type' => 'removed', 'name' => '', 'nip' => null, 'street' => '', 'postalCode' => '', 'city' => '', 'country' => ''], $invoice['buyer']);
        self::assertNull($invoice['buyer_email']);
        self::assertNull($invoice['buyer_nip']);
        self::assertTrue($invoice['personal_data_removed']);
    }

    public function testAPersonWithoutOtherDetailsIsTheBuyerAndKsefOffLeavesTheInvoiceOff(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('UPDATE configuration_shop_settings SET ksef_enabled = false');
        $orderId = InvoicingFixture::shippedOrder($connection);

        $this->issue($orderId);

        $invoice = InvoicingFixture::invoices($connection, $orderId)[0];
        self::assertEquals(['type' => 'person', 'name' => 'Jan Kowalski', 'nip' => null, 'street' => 'Długa 1', 'postalCode' => '00-950', 'city' => 'Warszawa', 'country' => 'PL'], $invoice['buyer']);
        self::assertSame('off', $invoice['ksef_status']);
    }

    public function testTheNumbersOfASeriesFollowEachOtherAndARolledBackIssueLeavesNoGap(): void
    {
        $connection = $this->connection();
        $series = InvoiceNumber::seriesOf(InvoiceKind::Vat, new \DateTimeImmutable());
        // Another month and the corrections are series of their own.
        $connection->executeStatement(
            "INSERT INTO invoicing_invoice (id, kind, series, sequence, number, order_id, order_number, order_placed_at, demo, issued_at, sale_date, seller, buyer, lines, rates, total_gross, total_net, total_vat, personal_data_removed, ksef_status, version)
             SELECT gen_random_uuid(), 'VAT', s, n, s || '/' || lpad(n::text, 6, '0'), gen_random_uuid(), 'R-1', now(), false, now(), current_date, '{}', '{}', '[]', '[]', 0, 0, 0, false, 'off', 1
             FROM (VALUES ('FV/1999/01'), ('KOR/' || ?::text)) AS series(s), generate_series(1, 7) n",
            [substr($series, 3)],
        );
        $first = InvoicingFixture::shippedOrder($connection);
        $rolledBack = InvoicingFixture::shippedOrder($connection);
        $second = InvoicingFixture::shippedOrder($connection);

        $this->issue($first);
        $connection->beginTransaction();
        $this->issue($rolledBack);
        $connection->rollBack();
        $this->entityManager()->clear();
        $this->issue($second);

        self::assertSame(1, InvoicingFixture::invoices($connection, $first)[0]['sequence']);
        self::assertSame([], InvoicingFixture::invoices($connection, $rolledBack));
        self::assertSame(2, InvoicingFixture::invoices($connection, $second)[0]['sequence']);
    }

    private function issue(string $orderId): void
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));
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

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
