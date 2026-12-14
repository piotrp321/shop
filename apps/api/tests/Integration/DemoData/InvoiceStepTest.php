<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Orders\InvoicesLoader;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\VatBreakdowns;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Persistence\Doctrine\PostgresInvoiceLocks;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The documents step of the generator (demo-data:invoices; docs/features/invoicing/spec.md, D14) with the profile small,
 * on shop_test in the transaction of the test, after the steps of the catalog, the prices and the orders: an invoice per
 * shipped order and a correction per return, numbered without a gap past the numbers already in a series, the same
 * documents Invoicing issues for the same order, and no event or e-mail.
 */
final class InvoiceStepTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    protected function setUp(): void
    {
        foreach (['ordering_order', 'invoicing_invoice'] as $table) {
            self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table)), 'shop_test has rows in '.$table.' that are not the ones of this test.');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        gc_collect_cycles();
        gc_mem_caches();
    }

    #[\PHPUnit\Framework\Attributes\Group('demo-data-smoke')]
    public function testEveryShippedOrderHasItsInvoiceAndEveryReturnItsCorrectionWithNumbersWithoutAGap(): void
    {
        $this->generatedSteps();
        $messages = $this->int($this->connection()->fetchOne('SELECT count(*) FROM messenger_messages'));

        $this->orderSteps();

        $connection = $this->connection();
        $shipped = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE shipped_at IS NOT NULL'));
        $returned = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE returned_at IS NOT NULL'));
        self::assertGreaterThan(1_000, $shipped);
        self::assertGreaterThan(10, $returned);
        self::assertSame($shipped, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'VAT'")));
        self::assertSame($returned, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'KOR' AND correction_kind = 'return'")));
        // One invoice per shipped order with its total, one correction per return with the refund taken back.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND (SELECT count(*) FROM invoicing_invoice i WHERE i.order_id = o.id AND i.kind = 'VAT' AND i.total_gross = o.total_gross AND i.version = CASE WHEN o.returned_at IS NULL THEN 1 ELSE 2 END) <> 1")));
        // The generator returns an order once and in full: its return is the one of its returned_at.
        self::assertSame($returned, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_return r JOIN ordering_order o ON o.id = r.order_id AND r.registered_at = o.returned_at')));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order_return r WHERE (SELECT count(*) FROM invoicing_invoice c JOIN invoicing_invoice i ON i.id = c.corrected_invoice_id AND i.order_id = r.order_id WHERE c.order_id = r.order_id AND c.kind = 'KOR' AND c.total_gross = -r.refund_amount AND c.issued_at = r.registered_at) <> 1")));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE NOT demo OR ksef_status <> 'off' OR personal_data_removed OR total_net + total_vat <> total_gross")));
        $this->assertNumbersWithoutAGap($connection);
        // No event, no scheduled message, no e-mail.
        self::assertSame($messages, $this->int($connection->fetchOne('SELECT count(*) FROM messenger_messages')));

        // Run again: nothing more.
        $this->succeeds('demo-data:invoices');
        self::assertSame($shipped + $returned, $this->int($connection->fetchOne('SELECT count(*) FROM invoicing_invoice')));
    }

    public function testTheStepNumbersPastTheDocumentsAlreadyInASeries(): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:order-numbers');
        $this->succeeds('demo-data:orders');
        // A document the shop issued before the step, first in the series of the month of its order's shipment.
        $orderId = $this->text($this->connection()->fetchOne('SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND returned_at IS NULL ORDER BY shipped_at DESC, id LIMIT 1 OFFSET 20'));
        $issued = $this->issueBeforeTheStep($orderId);

        $this->succeeds('demo-data:invoices');

        $connection = $this->connection();
        self::assertSame(1, $this->int($connection->fetchOne('SELECT count(*) FROM invoicing_invoice WHERE order_id = ?', [$orderId])), 'The order with a document gets no other.');
        self::assertSame($issued->number()->toString(), $this->text($connection->fetchOne('SELECT number FROM invoicing_invoice WHERE order_id = ?', [$orderId])));
        self::assertGreaterThan(1, $this->int($connection->fetchOne('SELECT count(*) FROM invoicing_invoice WHERE series = ?', [$issued->number()->series()])));
        $this->assertNumbersWithoutAGap($connection);
    }

    public function testTheDocumentsAreTheOnesInvoicingIssuesForTheSameOrder(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();
        // The orders that exercise the rules: returned, with a code, with more than one rate, with a variant, and plain.
        $orders = $connection->fetchFirstColumn(
            "(SELECT id FROM ordering_order WHERE returned_at IS NOT NULL ORDER BY id LIMIT 8)
             UNION (SELECT id FROM ordering_order WHERE discount_code IS NOT NULL AND shipped_at IS NOT NULL ORDER BY id LIMIT 8)
             UNION (SELECT o.id FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND (SELECT count(DISTINCT l.vat_rate_bp) FROM ordering_order_line l WHERE l.order_id = o.id) > 1 ORDER BY o.id LIMIT 8)
             UNION (SELECT o.id FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND EXISTS (SELECT 1 FROM ordering_order_line l WHERE l.order_id = o.id AND l.variant_label <> '') ORDER BY o.id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND returned_at IS NULL ORDER BY id DESC LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND pickup_point IS NOT NULL AND returned_at IS NULL ORDER BY id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND pickup_point IS NOT NULL AND returned_at IS NOT NULL ORDER BY id LIMIT 2)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND delivery_gross > 0 AND returned_at IS NOT NULL ORDER BY id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND delivery_gross = 0 ORDER BY id LIMIT 4)
             UNION (SELECT o.id FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND (SELECT count(*) FROM ordering_order_delivery_vat v WHERE v.order_id = o.id) > 1 ORDER BY o.id LIMIT 4)",
        );
        self::assertGreaterThan(20, \count($orders));
        // The delivery in the invoice: one line per share, a free delivery none, an order to a pickup point with the address of its billing details.
        $deliveryOrders = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE id = ANY(CAST(? AS uuid[])) AND delivery_gross > 0', ['{'.implode(',', array_map($this->text(...), $orders)).'}']));
        $pickupOrders = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE id = ANY(CAST(? AS uuid[])) AND pickup_point IS NOT NULL', ['{'.implode(',', array_map($this->text(...), $orders)).'}']));
        self::assertGreaterThan(0, $deliveryOrders);
        self::assertGreaterThan(0, $pickupOrders);
        $bus = $this->service(MessageBusInterface::class, 'command.bus');
        $entities = $this->service(EntityManagerInterface::class);
        $multiRate = 0;

        foreach ($orders as $orderId) {
            $orderId = $this->text($orderId);
            $generated = $this->documents($orderId);
            $invoice = $generated[0];
            self::assertSame(InvoiceKind::Vat, $invoice->kind(), $orderId);
            $multiRate += \count($invoice->rates()) > 1 ? 1 : 0;

            // The same order issued on the real path.
            $connection->executeStatement('DELETE FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
            $entities->clear();
            $bus->dispatch(new IssueInvoiceForOrder($orderId));
            $entities->clear();
            $issued = $this->documents($orderId);
            self::assertCount(1, $issued, $orderId);
            $expected = $issued[0];

            self::assertEquals($this->content($expected), $this->content($invoice), $orderId);
            self::assertEquals($expected->saleDate()->format('Y-m-d'), $invoice->saleDate()->format('Y-m-d'), $orderId);
            self::assertEquals($expected->paidAt(), $invoice->paidAt(), $orderId);
            self::assertEquals($expected->buyerEmail(), $invoice->buyerEmail(), $orderId);
            self::assertEquals($expected->order(), $invoice->order(), $orderId);

            $returned = $connection->fetchOne('SELECT returned_at FROM ordering_order WHERE id = ?', [$orderId]);
            if (null === $returned) {
                self::assertCount(1, $generated, $orderId);
                continue;
            }
            // A whole return takes back every line and sum of the invoice (D7): what the aggregate computes for it.
            self::assertCount(2, $generated, $orderId);
            $correction = $generated[1];
            self::assertSame(2, $invoice->version(), 'The invoice has the version a correction gives it.');
            $computed = $invoice->correctToZero(InvoiceId::fromString('0194c5e0-0000-7000-8000-000000000001'), InvoiceNumber::of(InvoiceNumber::seriesOf(InvoiceKind::Correction, $correction->issuedAt()), 1), $invoice->buyer(), $correction->issuedAt(), false);
            self::assertEquals(
                [$computed->lines(), $computed->rates(), $computed->totalGross(), $computed->totalNet(), $computed->totalVat(), $computed->buyer(), $computed->seller(), $computed->correctedInvoiceId()],
                [$correction->lines(), $correction->rates(), $correction->totalGross(), $correction->totalNet(), $correction->totalVat(), $correction->buyer(), $correction->seller(), $correction->correctedInvoiceId()],
                $orderId,
            );
            self::assertSame('Zwrot towaru', $correction->correctionReason());
        }
        self::assertGreaterThan(0, $multiRate, 'No order with more than one rate was compared.');
    }

    public function testTheRetentionBatchReadsTheGeneratedDocumentsThroughItsPartialIndex(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $this->analyze();

        // The batch of DbalInvoicePersonalData: the generated documents are demo, outside the partial index, so the batch
        // reads none of them (W3), with the planner's own choice (statistics of the step, no setting turned off).
        $plan = implode("\n", array_map($this->text(...), $this->connection()->fetchFirstColumn(
            "EXPLAIN SELECT id FROM invoicing_invoice WHERE (NOT demo) AND (NOT personal_data_removed) AND order_placed_at < CAST('2026-11-17' AS timestamptz)
             ORDER BY order_placed_at, id LIMIT 1000 FOR UPDATE SKIP LOCKED",
        )));
        self::assertStringContainsString('invoicing_invoice_retention_idx', $plan);
        self::assertStringNotContainsString('Seq Scan', $plan);
        self::assertStringNotContainsString('Sort', $plan);
    }

    public function testTheStepTakesTheLockOfASeriesThatInvoicingTakesAndItsLastNumber(): void
    {
        foreach ([['FV/2026/11', 7], ['KOR/2025/01', 1_234_567], ['FV/2024/12', \PHP_INT_MAX]] as [$series, $sequence]) {
            $sql = \sprintf("SELECT %s FROM (SELECT '%s' AS series, CAST(%d AS bigint) AS sequence) s", InvoicesLoader::number('series', 'sequence'), $series, $sequence);
            self::assertSame(InvoiceNumber::of($series, $sequence)->toString(), $this->connection()->fetchOne($sql), 'the number of the step is the number of Invoicing');
        }
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection()->getParams();
        $other = DriverManager::getConnection($params, new DbalConfiguration());
        try {
            $other->beginTransaction();
            foreach (['FV/2026/11', 'KOR/2025/01', 'FV/2024/12'] as $series) {
                new PostgresInvoiceLocks($other)->lockSeries([$series]);
                self::assertFalse((bool) $this->connection()->fetchOne('SELECT pg_try_advisory_xact_lock(CAST(? AS int), CAST(? AS int))', [InvoicesLoader::SERIES_NAMESPACE, InvoicesLoader::lockKey($series)]), $series);
            }
        } finally {
            $other->rollBack();
            $other->close();
        }
    }

    private function issueBeforeTheStep(string $orderId, int $sequence = 1): Invoice
    {
        $order = $this->service(InvoicedOrders::class)->get($orderId);
        self::assertNotNull($order);
        self::assertNotNull($order->shippedAt);
        $invoice = Invoice::issue(
            InvoiceId::fromString('0194c5e0-0000-7000-8000-0000000000aa'),
            InvoiceNumber::of(InvoiceNumber::seriesOf(InvoiceKind::Vat, $order->shippedAt), $sequence),
            $order->reference,
            new Seller('Sklep Demo sp. z o.o.', '1234563218', 'ul. Przykładowa 1', '00-001', 'Warszawa', 'PL'),
            $order->buyer(),
            $order->email,
            $order->lines,
            $this->service(VatBreakdowns::class)->summarize(InvoiceLine::grossByRate($order->lines)),
            $order->shippedAt,
            $order->paidAt,
            false,
            $order->shippedAt,
        );
        $this->service(InvoiceRepository::class)->add($invoice);

        return $invoice;
    }

    /**
     * The documents of the order through the repository of Invoicing (it reads them under a lock, so in a transaction).
     *
     * @return list<Invoice>
     */
    private function documents(string $orderId): array
    {
        $repository = $this->service(InvoiceRepository::class);

        return $this->service(EntityManagerInterface::class)->wrapInTransaction(static fn (): array => $repository->ofOrder($orderId));
    }

    private function assertNumbersWithoutAGap(Connection $connection): void
    {
        self::assertSame([], $connection->fetchAllAssociative(
            'SELECT series, count(*), min(sequence), max(sequence) FROM invoicing_invoice GROUP BY series
             HAVING count(*) <> max(sequence) OR min(sequence) <> 1 OR count(DISTINCT sequence) <> count(*)
                 OR bool_or(number <> '.InvoicesLoader::number('series', 'sequence').")
                 OR bool_or(series <> CASE kind WHEN 'VAT' THEN 'FV' ELSE 'KOR' END || '/' || to_char(issued_at AT TIME ZONE 'Europe/Warsaw', 'YYYY/MM'))",
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function content(Invoice $invoice): array
    {
        return ['lines' => $invoice->lines(), 'rates' => $invoice->rates(), 'gross' => $invoice->totalGross(), 'net' => $invoice->totalNet(), 'vat' => $invoice->totalVat(), 'buyer' => $invoice->buyer(), 'seller' => $invoice->seller()];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class, ?string $id = null): object
    {
        $service = self::getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
