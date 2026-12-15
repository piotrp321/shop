<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing\Persistence;

use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Query\BackofficeInvoiceCursor;
use App\Invoicing\Application\Query\BackofficeInvoiceSort;
use App\Invoicing\Application\Query\InvoiceSearchTerm;
use App\Invoicing\Application\Query\ListBackofficeInvoices;
use App\Invoicing\Domain\InvoiceKind;
use App\Invoicing\Domain\KsefStatus;
use App\Invoicing\Infrastructure\Ordering\QueryBusOrderIds;
use App\Invoicing\Infrastructure\Persistence\Doctrine\ListBackofficeInvoicesHandler;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every page of the invoice list of the panel (docs/features/invoicing/spec.md, F14, "Indeksy") reads an index, on
 * shop_test rolled back after each test: the first page and a page after a cursor, planned with scans and sorts made
 * costly. Without a search the index gives the order of the page (no Sort node); the first page of a search reads the
 * index of its term and sorts its few rows.
 */
final class BackofficeInvoiceListPlanTest extends KernelTestCase
{
    private const string COMPANY = '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}';
    /** An account with a few of the copies of manyAcceptedInvoices(). */
    private const string CUSTOMER = 'customer-7';

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
    }

    public function testEachSortAndFilterReadsItsIndexInTheOrderOfThePage(): void
    {
        [$orderNumber, $documentNumber] = $this->documents();
        $from = new \DateTimeImmutable('2026-12-01 00:00:00+00:00');
        $before = new \DateTimeImmutable('2027-01-01 00:00:00+00:00');
        $nip = InvoiceSearchTerm::parse('5260250274');
        $order = InvoiceSearchTerm::parse($orderNumber);
        $document = InvoiceSearchTerm::parse($documentNumber);
        self::assertNotNull($nip);
        self::assertNotNull($order);
        self::assertNotNull($document);

        $ordered = [
            'newest' => [new ListBackofficeInvoices(), ['invoicing_invoice_issued_at_id_idx']],
            'oldest' => [new ListBackofficeInvoices(sort: BackofficeInvoiceSort::IssuedAscending), ['invoicing_invoice_issued_at_id_idx']],
            'highest' => [new ListBackofficeInvoices(sort: BackofficeInvoiceSort::TotalDescending), ['invoicing_invoice_total_gross_id_idx']],
            'lowest' => [new ListBackofficeInvoices(sort: BackofficeInvoiceSort::TotalAscending), ['invoicing_invoice_total_gross_id_idx']],
            'days' => [new ListBackofficeInvoices(issuedFrom: $from, issuedBefore: $before), ['invoicing_invoice_issued_at_id_idx']],
            'kind' => [new ListBackofficeInvoices(kind: InvoiceKind::Correction), ['invoicing_invoice_kind_issued_at_id_idx']],
            'kind and days' => [new ListBackofficeInvoices(kind: InvoiceKind::Vat, issuedFrom: $from, issuedBefore: $before, sort: BackofficeInvoiceSort::IssuedAscending), ['invoicing_invoice_kind_issued_at_id_idx', 'invoicing_invoice_issued_at_id_idx']],
            'state in KSeF' => [new ListBackofficeInvoices(ksefStatus: KsefStatus::Queued), ['invoicing_invoice_ksef_status_issued_at_id_idx']],
            'kind and state' => [new ListBackofficeInvoices(kind: InvoiceKind::Vat, ksefStatus: KsefStatus::Queued), ['invoicing_invoice_ksef_status_issued_at_id_idx', 'invoicing_invoice_kind_issued_at_id_idx']],
            'NIP' => [new ListBackofficeInvoices(search: $nip, kind: InvoiceKind::Vat, issuedFrom: $from), ['invoicing_invoice_buyer_nip_issued_at_id_idx']],
            'customer' => [new ListBackofficeInvoices(customerId: self::CUSTOMER), ['invoicing_invoice_customer_issued_at_id_idx']],
            'customer, kind and days' => [new ListBackofficeInvoices(kind: InvoiceKind::Vat, issuedFrom: $from, issuedBefore: $before, sort: BackofficeInvoiceSort::IssuedAscending, customerId: self::CUSTOMER), ['invoicing_invoice_customer_issued_at_id_idx']],
        ];
        foreach ($ordered as $case => [$query, $indexes]) {
            foreach ($this->plans($query) as $plan) {
                self::assertMatchesRegularExpression('/'.implode('|', $indexes).'/', $plan, $case."\n".$plan);
                self::assertStringNotContainsString('Seq Scan', $plan, $case."\n".$plan);
                self::assertDoesNotMatchRegularExpression('/^\s*(->\s*)?Sort\b/m', $plan, $case."\n".$plan);
            }
        }

        $searched = [
            'NIP by the total' => [new ListBackofficeInvoices(search: $nip, sort: BackofficeInvoiceSort::TotalDescending), 'invoicing_invoice_buyer_nip_issued_at_id_idx'],
            'order' => [new ListBackofficeInvoices(search: $order, ksefStatus: KsefStatus::Queued), 'invoicing_invoice_order_idx'],
            'document' => [new ListBackofficeInvoices(search: $document, sort: BackofficeInvoiceSort::TotalAscending), 'invoicing_invoice_number_key'],
        ];
        foreach ($searched as $case => [$query, $index]) {
            [$first, $next] = $this->plans($query, sorted: true);
            self::assertStringContainsString($index, $first, $case."\n".$first);
            // After a cursor the planner may as well walk the index of the sort from the cursor, filtering by the term.
            foreach ([$first, $next] as $plan) {
                self::assertStringContainsString('Index', $plan, $case."\n".$plan);
                self::assertStringNotContainsString('Seq Scan', $plan, $case."\n".$plan);
            }
        }
    }

    /**
     * The plans of the first page of the query and of the page after its first row, with scans made costly, and sorts
     * too unless `sorted`: the few rows of a search are sorted.
     *
     * @return list<string>
     */
    private function plans(ListBackofficeInvoices $query, bool $sorted = false): array
    {
        $recording = RecordingConnection::like($this->connection);
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        // The count goes through the other connection: the recorded last query is the page.
        $handler = new ListBackofficeInvoicesHandler($recording, new BoundedCounter($this->connection), new QueryBusOrderIds($bus));
        $page = $handler(self::query($query, null));
        self::assertNotSame([], $page->items, 'the query finds documents');
        $plans = [$this->plan($recording, $sorted)];
        $handler(self::query($query, BackofficeInvoiceCursor::after($page->items[0], $query->sort)->encode()));
        $plans[] = $this->plan($recording, $sorted);

        return $plans;
    }

    private function plan(RecordingConnection $recording, bool $sorted): string
    {
        $plan = $recording->planOfTheLastQuery($this->connection);
        if ($sorted) {
            $this->connection->executeStatement('SET LOCAL enable_sort = on');
            $plan = $recording->planOfTheLastQuery($this->connection, steerAwayFromScans: false);
            $this->connection->executeStatement('SET LOCAL enable_sort = off');
        }

        return $plan;
    }

    /**
     * The query at the largest page size of the list.
     */
    private static function query(ListBackofficeInvoices $query, ?string $after): ListBackofficeInvoices
    {
        return new ListBackofficeInvoices($query->search, $query->kind, $query->ksefStatus, $query->issuedFrom, $query->issuedBefore, $query->sort, $after, ListBackofficeInvoices::MAX_PER_PAGE, $query->customerId);
    }

    /**
     * Invoices of three orders (one to a company), each corrected to a company: corrections to zero and new invoices.
     *
     * @return array{string, string} the number of an order and of a document
     */
    private function documents(): array
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $orderNumber = '';
        $documentNumber = '';
        foreach ([null, self::COMPANY, null] as $billingDetails) {
            $orderId = InvoicingFixture::shippedOrder($this->connection, billingDetails: $billingDetails);
            $bus->dispatch(new IssueInvoiceForOrder($orderId));
            $invoice = InvoicingFixture::invoices($this->connection, $orderId)[0];
            self::assertIsString($invoice['id']);
            if (null === $billingDetails) {
                $bus->dispatch(new CorrectInvoiceBuyer($invoice['id'], 1, 'company', 'Firma Żółw sp. z o.o.', '5260250274', 'Długa 2', '00-951', 'Kraków'));
            }
            self::assertIsString($invoice['order_number']);
            self::assertIsString($invoice['number']);
            [$orderNumber, $documentNumber] = [$invoice['order_number'], $invoice['number']];
        }
        $this->manyAcceptedInvoices($documentNumber);
        $this->connection->executeStatement('ANALYZE invoicing_invoice');

        return [$orderNumber, $documentNumber];
    }

    /**
     * Copies of an invoice to people, accepted in KSeF, issued a minute apart before it: corrections, queued documents
     * and NIPs become as rare as they are in a shop, so the planner weighs the indexes as it would there.
     */
    private function manyAcceptedInvoices(string $number): void
    {
        /** @var list<string> $columns */
        $columns = $this->connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'invoicing_invoice' ORDER BY ordinal_position");
        $copied = [
            'id' => 'gen_random_uuid()',
            'order_id' => 'gen_random_uuid()',
            'sequence' => '500000 + g',
            'number' => "series || '/' || (500000 + g)",
            'issued_at' => "issued_at - g * interval '1 minute'",
            'buyer_nip' => 'NULL',
            'ksef_status' => "'accepted'",
            // A few documents of each of many accounts, one of them CUSTOMER.
            'customer_id' => "'customer-' || (g % 100)",
        ];
        $this->connection->executeStatement(\sprintf(
            'INSERT INTO invoicing_invoice (%s) SELECT %s FROM invoicing_invoice, generate_series(1, 400) AS g WHERE number = ?',
            implode(', ', $columns),
            implode(', ', array_map(static fn (string $column): string => $copied[$column] ?? $column, $columns)),
        ), [$number]);
    }
}
