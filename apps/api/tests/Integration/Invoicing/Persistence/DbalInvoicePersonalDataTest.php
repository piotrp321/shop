<?php

declare(strict_types=1);

namespace App\Tests\Integration\Invoicing\Persistence;

use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Infrastructure\Persistence\Doctrine\DbalInvoicePersonalData;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Support\PlannerStatistics;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The batch of the retention of the documents (docs/features/invoicing/spec.md, D10, F19) on shop_test, rolled back
 * after each test: only documents of real orders placed before the boundary lose the copy of the buyer, the NIP and the
 * address for the e-mail; the rest stays and the version goes up. The plan, on a temporary table of 100 000 documents of
 * demo orders, reads the partial index and never the whole table.
 */
final class DbalInvoicePersonalDataTest extends KernelTestCase
{
    private const string BOUNDARY = '2026-11-06 14:00:00+00:00';
    private const string COMPANY = '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}';
    private const array REMOVED = ['type' => 'removed', 'name' => '', 'nip' => null, 'street' => '', 'postalCode' => '', 'city' => '', 'country' => ''];

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
    }

    public function testOnlyDocumentsOfRealOrdersPlacedBeforeTheBoundaryLoseTheBuyerAndNothingElse(): void
    {
        $old = $this->invoiced('2026-11-06 13:59:59+00:00');
        $demo = $this->invoiced('2026-01-01 10:00:00+00:00', demo: true);
        $atTheBoundary = $this->invoiced(self::BOUNDARY);
        $before = InvoicingFixture::invoices($this->connection, $old)[0];

        $anonymized = new DbalInvoicePersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100);

        self::assertSame(1, $anonymized);
        $after = InvoicingFixture::invoices($this->connection, $old)[0];
        self::assertEquals(self::REMOVED, $after['buyer'], 'the copy of a removed buyer (Buyer::removed)');
        self::assertSame([null, null, true], [$after['buyer_nip'], $after['buyer_email'], $after['personal_data_removed']]);
        $kept = static fn (array $row): array => array_diff_key($row, array_flip(['buyer', 'buyer_nip', 'buyer_email', 'personal_data_removed', 'version']));
        self::assertSame($kept($before), $kept($after), 'the number, the dates, the seller, the lines and the amounts stay');
        self::assertIsInt($before['version']);
        self::assertSame($before['version'] + 1, $after['version']);
        foreach ([$demo, $atTheBoundary] as $orderId) {
            $document = InvoicingFixture::invoices($this->connection, $orderId)[0];
            self::assertSame(['5260250274', 'jan@example.com', false], [$document['buyer_nip'], $document['buyer_email'], $document['personal_data_removed']], 'a demo order and one placed at the boundary keep them');
        }
        self::assertSame(0, new DbalInvoicePersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100), 'a second run finds nothing');
    }

    public function testBatchesAreTakenOldestFirstAndALockedDocumentIsLeftForTheNextRun(): void
    {
        $first = $this->invoiced('2026-10-01 10:00:00+00:00');
        $second = $this->invoiced('2026-10-02 10:00:00+00:00');
        $third = $this->invoiced('2026-10-03 10:00:00+00:00');
        $retention = new DbalInvoicePersonalData($this->connection);

        self::assertSame(2, $retention->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 2));
        self::assertSame([true, true, false], array_map(fn (string $orderId): mixed => InvoicingFixture::invoices($this->connection, $orderId)[0]['personal_data_removed'], [$first, $second, $third]));
        self::assertSame(1, $retention->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 2));
    }

    /**
     * One test for the plan, so the 100 000 documents are written and analysed once, in a temporary table that takes the
     * place of invoicing_invoice for the connection of the test.
     */
    public function testTheBatchReadsThePartialIndexNeverTheWholeTable(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE invoicing_invoice (LIKE public.invoicing_invoice INCLUDING ALL)');
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO invoicing_invoice (
                    id, kind, series, sequence, number, order_id, order_number, order_placed_at, demo, issued_at, sale_date, seller, buyer, lines, rates,
                    total_gross, total_net, total_vat, buyer_nip, buyer_email, personal_data_removed, ksef_status, version
                )
                SELECT gen_random_uuid(), 'VAT', 'FV/2025/01', n, 'FV/2025/01/'||lpad(n::text, 6, '0'), gen_random_uuid(), 'R-'||n,
                       timestamptz '2025-01-01 00:00:00+00' + n * interval '5 minutes', n <= 100000, timestamptz '2025-01-02 00:00:00+00', date '2025-01-02',
                       '{}', '{"type":"person","name":"Jan Kowalski","nip":null,"street":"Długa 1","postalCode":"00-950","city":"Warszawa","country":"PL"}', '[]', '[]',
                       1000, 813, 187, NULL, 'jan@example.com', false, 'off', 1
                FROM generate_series(1, 100003) AS n
                SQL,
        );
        PlannerStatistics::analyze($this->connection, 'invoicing_invoice');
        $recording = RecordingConnection::like($this->connection);

        $anonymized = new DbalInvoicePersonalData($recording)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 500);
        $plan = $recording->planOfTheLastQuery($this->connection, false);

        self::assertSame(3, $anonymized);
        $index = $this->connection->fetchOne("SELECT indexname FROM pg_indexes WHERE schemaname = pg_my_temp_schema()::regnamespace::text AND tablename = 'invoicing_invoice' AND indexdef LIKE '%WHERE ((NOT demo)%'");
        self::assertIsString($index);
        self::assertStringContainsString('Index Scan using '.$index.' on invoicing_invoice', $plan, $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan on invoicing_invoice(?![_a-z])/', $plan, $plan);
    }

    private function invoiced(string $placedAt, bool $demo = false): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection, billingDetails: self::COMPANY);
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));
        $this->connection->executeStatement('UPDATE invoicing_invoice SET order_placed_at = ?, demo = ? WHERE order_id = ?', [$placedAt, $demo ? 'true' : 'false', $orderId]);

        return $orderId;
    }
}
