<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Orders\InvoicesLoader;
use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Port\InvoicedOrders;
use App\Invoicing\Application\Port\VatBreakdowns;
use App\Invoicing\Domain\Invoice;
use App\Invoicing\Domain\InvoiceId;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\InvoiceLine;
use App\Invoicing\Domain\InvoiceNumber;
use App\Invoicing\Domain\InvoiceRepository;
use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Domain\Seller;
use App\Invoicing\Infrastructure\Ksef\FakeKsefGateway;
use App\Invoicing\Infrastructure\Persistence\Doctrine\PostgresInvoiceLocks;
use App\Shared\Domain\Nip;
use App\Tests\Support\StatementCounter;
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
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $counter->record();

        try {
            $this->orderSteps();
        } finally {
            $statements = $counter->recorded();
        }

        // The documents are joined without nested loops (docs/features/demo-data/spec.md, "Dokumenty"): the order of the statements, not a plan, so it holds at any size.
        $nestedLoopsOff = array_search('SET LOCAL enable_nestloop = off', $statements, true);
        $inserts = array_keys(array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO invoicing_invoice ')));
        self::assertIsInt($nestedLoopsOff, 'The step does not turn nested loops off.');
        self::assertCount(2, $inserts, 'The invoices and the corrections.');
        self::assertLessThan(min($inserts), $nestedLoopsOff);

        $connection = $this->connection();
        $shipped = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE shipped_at IS NOT NULL'));
        $returned = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_return'));
        self::assertGreaterThan(1_000, $shipped);
        self::assertGreaterThan(10, $returned);
        self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order o WHERE o.status <> 'returned' AND EXISTS (SELECT 1 FROM ordering_order_return r WHERE r.order_id = o.id)")), 'No partial return.');
        self::assertSame($shipped, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'VAT'")));
        self::assertSame($returned, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'KOR' AND correction_kind = 'return'")));
        // One invoice per shipped order with its total and a version per correction, one correction per return with its refund taken back.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND (SELECT count(*) FROM invoicing_invoice i WHERE i.order_id = o.id AND i.kind = 'VAT' AND i.total_gross = o.total_gross AND i.version = CASE i.ksef_status WHEN 'accepted' THEN 3 ELSE 1 END + (SELECT count(*) FROM ordering_order_return r WHERE r.order_id = o.id)) <> 1")));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order_return r WHERE (SELECT count(*) FROM invoicing_invoice c JOIN invoicing_invoice i ON i.id = c.corrected_invoice_id AND i.order_id = r.order_id WHERE c.order_id = r.order_id AND c.kind = 'KOR' AND c.total_gross = -r.refund_amount AND c.issued_at = r.registered_at) <> 1")));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE NOT demo OR ksef_status NOT IN ('off', 'accepted') OR personal_data_removed OR total_net + total_vat <> total_gross")));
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
             UNION (SELECT o.id FROM ordering_order o WHERE (SELECT count(*) FROM ordering_order_return r WHERE r.order_id = o.id) > 1 ORDER BY o.id LIMIT 8)
             UNION (SELECT o.id FROM ordering_order o WHERE o.status = 'delivered' AND EXISTS (SELECT 1 FROM ordering_order_return r WHERE r.order_id = o.id) ORDER BY o.id LIMIT 8)
             UNION (SELECT id FROM ordering_order WHERE discount_code IS NOT NULL AND shipped_at IS NOT NULL ORDER BY id LIMIT 8)
             UNION (SELECT o.id FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND (SELECT count(DISTINCT l.vat_rate_bp) FROM ordering_order_line l WHERE l.order_id = o.id) > 1 ORDER BY o.id LIMIT 8)
             UNION (SELECT o.id FROM ordering_order o WHERE o.shipped_at IS NOT NULL AND EXISTS (SELECT 1 FROM ordering_order_line l WHERE l.order_id = o.id AND l.variant_label <> '') ORDER BY o.id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND returned_at IS NULL ORDER BY id DESC LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND pickup_point IS NOT NULL AND returned_at IS NULL ORDER BY id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND pickup_point IS NOT NULL AND returned_at IS NOT NULL ORDER BY id LIMIT 2)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND billing_details->>'type' = 'company' AND pickup_point IS NULL ORDER BY id LIMIT 4)
             UNION (SELECT id FROM ordering_order WHERE shipped_at IS NOT NULL AND billing_details->>'type' = 'company' AND returned_at IS NOT NULL ORDER BY id LIMIT 4)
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
        $returnCorrections = 0;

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

            $returns = $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_return WHERE order_id = ?', [$orderId]));
            self::assertCount(1 + $returns, $generated, $orderId);
            self::assertSame((KsefStatus::Accepted === $invoice->ksefStatus() ? 3 : 1) + $returns, $invoice->version(), 'The invoice has the version its corrections give it (after the three of the sending and the acceptance in KSeF).');
            if (0 === $returns) {
                continue;
            }
            // Each return has the correction Invoicing issues for it (D7), in the order of the returns.
            $entities->clear();
            $bus->dispatch(new CorrectInvoiceForReturn($orderId));
            $entities->clear();
            $real = \array_slice($this->documents($orderId), 1);
            self::assertCount($returns, $real, $orderId);
            $returnCorrections += $returns;
            foreach (\array_slice($generated, 1) as $position => $correction) {
                $computed = $real[$position];
                self::assertEquals(
                    [$computed->lines(), $computed->rates(), $computed->totalGross(), $computed->totalNet(), $computed->totalVat(), $computed->buyer(), $computed->seller(), $computed->correctionReason()],
                    [$correction->lines(), $correction->rates(), $correction->totalGross(), $correction->totalNet(), $correction->totalVat(), $correction->buyer(), $correction->seller(), $correction->correctionReason()],
                    $orderId.' '.$position,
                );
                self::assertSame($invoice->id()->toString(), $correction->correctedInvoiceId()?->toString());
            }
        }
        self::assertGreaterThan(20, $returnCorrections);
        self::assertGreaterThan(0, $multiRate, 'No order with more than one rate was compared.');
    }

    public function testTheKsefStateAndTheBuyerOfTheDocumentsFollowTheRulesOfTheShop(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();
        $from = "CAST('2026-04-01 00:00:00 Europe/Warsaw' AS timestamptz)";

        // D14: off before KSeF was turned on, accepted after it; a correction has the state of its invoice.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'VAT' AND (issued_at < $from) <> (ksef_status = 'off')")));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice c JOIN invoicing_invoice i ON i.id = c.corrected_invoice_id WHERE c.kind = 'KOR' AND c.ksef_status <> i.ksef_status")));
        // Accepted as long after the sending (the time in the reference, UTC) as the gateway takes.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM invoicing_invoice WHERE ksef_status = 'accepted' AND date_trunc('second', ksef_accepted_at)"
            ." <> to_timestamp(left(ksef_reference, 14), 'YYYYMMDDHH24MISS')::timestamp AT TIME ZONE 'UTC' + make_interval(secs => ?)",
            [FakeKsefGateway::PROCESSING_SECONDS],
        )));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE ksef_status = 'off' AND (ksef_reference IS NOT NULL OR ksef_number IS NOT NULL OR ksef_accepted_at IS NOT NULL OR ksef_error IS NOT NULL)")));
        foreach (["kind = 'VAT' AND ksef_status = 'off'", "kind = 'VAT' AND ksef_status = 'accepted'", "kind = 'KOR' AND ksef_status = 'off'", "kind = 'KOR' AND ksef_status = 'accepted'"] as $where) {
            self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE $where")), $where);
        }

        // The accepted ones have the reference and the number of the fake KSeF, the acceptance after its processing.
        $rows = $connection->fetchAllAssociative("SELECT i.kind, i.issued_at, i.version, i.ksef_reference, i.ksef_number, i.ksef_accepted_at, i.seller->>'nip' AS nip,
                (SELECT count(*) FROM invoicing_invoice c WHERE c.corrected_invoice_id = i.id) AS corrections
            FROM invoicing_invoice i WHERE i.ksef_status = 'accepted' ORDER BY i.number");
        self::assertGreaterThan(100, \count($rows));
        foreach ($rows as $row) {
            $issuedAt = new \DateTimeImmutable($this->text($row['issued_at']));
            $acceptedAt = new \DateTimeImmutable($this->text($row['ksef_accepted_at']));
            $number = $this->text($row['ksef_number']);
            $nip = $this->text($row['nip']);
            self::assertTrue(KsefNumber::isValid($number), $number);
            self::assertSame(1, preg_match('#^(\d{14})-(\d{10})-([0-9A-F]{12})$#D', $this->text($row['ksef_reference']), $parts), $number);
            self::assertSame($issuedAt->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis'), $parts[1], 'sent when issued');
            self::assertSame($nip, $parts[2]);
            self::assertSame(KsefNumber::of($nip, $acceptedAt, $parts[3])->toString(), $number);
            self::assertSame($issuedAt->getTimestamp() + FakeKsefGateway::PROCESSING_SECONDS, $acceptedAt->getTimestamp());
            self::assertSame('VAT' === $row['kind'] ? 3 + $this->int($row['corrections']) : 3, $this->int($row['version']));
        }

        // The version is the one of the real path: issued (queued), sent, accepted.
        $orderId = $this->text($connection->fetchOne("SELECT i.order_id FROM invoicing_invoice i WHERE i.kind = 'VAT' AND i.ksef_status = 'accepted' AND NOT EXISTS (SELECT 1 FROM invoicing_invoice c WHERE c.corrected_invoice_id = i.id) ORDER BY i.number LIMIT 1"));
        $stored = $this->documents($orderId)[0];
        self::assertSame(KsefStatus::Accepted, $stored->ksefStatus());
        $ksef = $stored->ksef();
        self::assertNotNull($ksef);
        self::assertNotNull($ksef->number);
        self::assertNotNull($ksef->acceptedAt);
        $connection->executeStatement('DELETE FROM invoicing_invoice WHERE order_id = ?', [$orderId]);
        $this->service(EntityManagerInterface::class)->clear();
        $issued = $this->issuedByInvoicing($orderId, 1, true);
        $issued->sentToKsef($ksef->reference);
        $issued->acceptedInKsef($ksef->number, $ksef->acceptedAt);
        self::assertSame($stored->version(), $issued->version());
    }

    public function testACompanyBuyerIsACompanyWithItsNipOnTheInvoiceAndItsCorrection(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();

        $companies = $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'VAT' AND buyer->>'type' = 'company'"));
        $invoices = $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'VAT'"));
        self::assertGreaterThan($invoices * 0.05, $companies);
        self::assertLessThan($invoices * 0.25, $companies);
        // The company is the one of the billing details of the order; the others are people without a NIP.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice i JOIN ordering_order o ON o.id = i.order_id
            WHERE (o.billing_details->>'type' = 'company') <> (i.buyer->>'type' = 'company')
               OR (i.buyer->>'type' = 'company' AND (i.buyer_nip IS DISTINCT FROM i.buyer->>'nip' OR i.buyer->>'nip' IS DISTINCT FROM o.billing_details->>'nip' OR i.buyer->>'name' IS DISTINCT FROM o.billing_details->>'name'))
               OR (i.buyer->>'type' = 'person' AND (i.buyer_nip IS NOT NULL OR i.buyer->>'nip' IS NOT NULL))")));
        foreach ($connection->fetchFirstColumn('SELECT DISTINCT buyer_nip FROM invoicing_invoice WHERE buyer_nip IS NOT NULL') as $nip) {
            self::assertNotNull(Nip::digits($this->text($nip)), $this->text($nip));
        }
        // The correction has the buyer of its invoice.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice c JOIN invoicing_invoice i ON i.id = c.corrected_invoice_id WHERE c.kind = 'KOR' AND (c.buyer <> i.buyer OR c.buyer_nip IS DISTINCT FROM i.buyer_nip)")));
        self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_invoice WHERE kind = 'KOR' AND buyer_nip IS NOT NULL")));
        // The account of a company has its company in the remembered billing details, as in its orders.
        self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_billing_profile WHERE type = 'company'")));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM invoicing_billing_profile p
            LEFT JOIN LATERAL (SELECT o.billing_details AS b FROM ordering_order o WHERE o.customer_id = p.customer_id ORDER BY o.placed_at, o.id LIMIT 1) f ON true
            WHERE EXISTS (SELECT 1 FROM ordering_order o WHERE o.customer_id = p.customer_id AND o.billing_details IS DISTINCT FROM f.b)
               OR p.name IS DISTINCT FROM f.b->>'name' OR p.nip IS DISTINCT FROM f.b->>'nip' OR p.street IS DISTINCT FROM f.b->>'street'
               OR p.postal_code IS DISTINCT FROM f.b->>'postalCode' OR p.city IS DISTINCT FROM f.b->>'city'")));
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
        $invoice = $this->issuedByInvoicing($orderId, $sequence, false);
        $this->service(InvoiceRepository::class)->add($invoice);

        return $invoice;
    }

    /**
     * The invoice of the order as the aggregate issues it (not stored), with KSeF on or off.
     */
    private function issuedByInvoicing(string $orderId, int $sequence, bool $ksef): Invoice
    {
        $order = $this->service(InvoicedOrders::class)->get($orderId);
        self::assertNotNull($order);
        self::assertNotNull($order->shippedAt);

        return Invoice::issue(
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
            $ksef,
            $order->shippedAt,
        );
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
