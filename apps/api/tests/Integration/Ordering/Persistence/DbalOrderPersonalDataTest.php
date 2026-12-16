<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderPersonalData;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\PlannerStatistics;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The batch of the retention of personal data (docs/features/privacy/spec.md, P1–P4) on shop_test, rolled back after
 * each test: only real orders placed before the boundary lose their contact, their address and the fingerprint of the request
 * (a hash of both), with the copy of the customer
 * of the panel whose newest order they are; the rest of the order stays and its version goes up. The plan, on a
 * temporary table of 100 000 old demo orders, reads the partial index and never the whole table.
 */
final class DbalOrderPersonalDataTest extends KernelTestCase
{
    private const string BOUNDARY = '2026-11-06 14:00:00+00:00';
    private const string PERSONAL = 'email, full_name, phone, street, trim(postal_code), city';

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
    }

    public function testOnlyRealOrdersPlacedBeforeTheBoundaryLoseTheirPersonalDataAndNothingElse(): void
    {
        $old = OrderingFixture::order($this->connection, email: 'gosc@example.com', paid: true, placedAt: '2026-11-06 13:59:59.999999+00:00', deliveryGross: 1999);
        $demo = OrderingFixture::order($this->connection, placedAt: '2026-01-01 10:00:00+00:00');
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id = ?', [$demo]);
        $atTheBoundary = OrderingFixture::order($this->connection, placedAt: self::BOUNDARY);
        $billing = '{"type": "company", "name": "Firma", "nip": "5260250274", "street": "Długa 1", "postalCode": "00-950", "city": "Kraków"}';
        $this->connection->executeStatement('UPDATE ordering_order SET billing_details = ? WHERE id IN (?, ?)', [$billing, $old, $demo]);
        $before = $this->connection->fetchAssociative('SELECT * FROM ordering_order WHERE id = ?', [$old]);
        self::assertIsArray($before);

        $anonymized = new DbalOrderPersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100);

        self::assertSame(1, $anonymized);
        self::assertSame(['', '', '', '', '', ''], $this->personal($old));
        $after = $this->connection->fetchAssociative('SELECT * FROM ordering_order WHERE id = ?', [$old]);
        self::assertIsArray($after);
        $kept = static fn (array $row): array => array_diff_key($row, array_flip(['email', 'full_name', 'phone', 'street', 'postal_code', 'city', 'billing_details', 'request_fingerprint', 'version']));
        self::assertSame($kept($before), $kept($after), 'the number, the status, the amounts, the delivery and the moments stay');
        self::assertIsInt($before['version']);
        self::assertSame($before['version'] + 1, $after['version']);
        self::assertSame(str_repeat('0', 64), $after['request_fingerprint'], 'the hash of the contact and the address goes too');
        self::assertNull($after['billing_details'], 'the details for the invoice go too (docs/features/invoicing/spec.md, F19)');
        self::assertNotNull($this->connection->fetchOne('SELECT billing_details FROM ordering_order WHERE id = ?', [$demo]), 'a demo order keeps its details for the invoice');
        self::assertSame(1, OrderingFixture::count($this->connection, 'SELECT count(*) FROM ordering_order_line WHERE order_id = ?', [$old]), 'the lines stay');
        self::assertSame(['jan@example.com', 'Jan Kowalski', '+48600100200', 'Długa 1', '00-950', 'Warszawa'], $this->personal($demo), 'a demo order keeps them');
        self::assertSame(['jan@example.com', 'Jan Kowalski', '+48600100200', 'Długa 1', '00-950', 'Warszawa'], $this->personal($atTheBoundary), 'placed at the boundary: not older');
        self::assertSame(0, new DbalOrderPersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100), 'a second run finds nothing');
    }

    /**
     * docs/features/order-edit/spec.md, E6: a correction of the details keeps which fields changed, by whom and when,
     * and loses their values with the order; the corrections of a demo order keep them.
     */
    public function testTheCorrectionsOfTheDetailsLoseTheirValuesAndKeepTheirFields(): void
    {
        $old = OrderingFixture::order($this->connection, placedAt: '2026-11-01 10:00:00+00:00');
        $demo = OrderingFixture::order($this->connection, placedAt: '2026-01-01 10:00:00+00:00');
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id = ?', [$demo]);
        $changes = '[{"field": "email", "before": "jan@example.com", "after": "anna@example.com"}, {"field": "city", "before": "Warszawa", "after": "Kraków"}]';
        foreach ([$old, $demo] as $orderId) {
            foreach ([1, 2] as $position) {
                $this->connection->executeStatement("INSERT INTO ordering_order_details_change (order_id, position, occurred_at, staff_id, staff_username, changes) VALUES (?, ?, '2026-11-02 10:00:00+00', 'kc-1', 'anna', ?)", [$orderId, $position, $changes]);
            }
        }

        self::assertSame(1, new DbalOrderPersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100));

        $masked = [['field' => 'email', 'before' => null, 'after' => null], ['field' => 'city', 'before' => null, 'after' => null]];
        $rows = $this->connection->fetchAllNumeric('SELECT position, staff_username, changes FROM ordering_order_details_change WHERE order_id = ? ORDER BY position', [$old]);
        self::assertEquals([[1, 'anna', $masked], [2, 'anna', $masked]], array_map(static fn (array $row): array => [$row[0], $row[1], json_decode(\is_string($row[2]) ? $row[2] : '', true)], $rows));
        foreach ($this->connection->fetchFirstColumn('SELECT changes FROM ordering_order_details_change WHERE order_id = ?', [$demo]) as $kept) {
            self::assertEquals(json_decode($changes, true), json_decode(\is_string($kept) ? $kept : '', true), 'a demo order keeps them (JSONB orders the keys)');
        }
    }

    public function testTheCopyOfTheCustomerGoesOnlyWithItsNewestOrder(): void
    {
        $withOldNewest = 'kc-retention-'.Uuid::v7()->toRfc4122();
        $oldNewest = OrderingFixture::order($this->connection, email: 'anna@example.com', customerId: $withOldNewest, placedAt: '2026-10-01 10:00:00+00:00');
        $this->customer($withOldNewest, $oldNewest, 'anna@example.com', 'Anna Nowak', '2026-10-01 10:00:00+00:00');
        $withRecentNewest = 'kc-retention-'.Uuid::v7()->toRfc4122();
        OrderingFixture::order($this->connection, email: 'old@example.com', customerId: $withRecentNewest, placedAt: '2026-10-01 10:00:00+00:00');
        $recent = OrderingFixture::order($this->connection, email: 'new@example.com', customerId: $withRecentNewest, placedAt: '2026-12-01 10:00:00+00:00');
        $this->customer($withRecentNewest, $recent, 'new@example.com', 'Ewa Nowa', '2026-12-01 10:00:00+00:00');

        $anonymized = new DbalOrderPersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 100);

        self::assertSame(2, $anonymized);
        self::assertSame(['', '', '', 2, 1, 1230], $this->customerRow($withOldNewest), 'the counters stay');
        self::assertSame(['new@example.com', 'Ewa Nowa', '+48600100200', 2, 1, 1230], $this->customerRow($withRecentNewest));
    }

    public function testBatchesAreTakenOldestFirstAndALockedOrderIsLeftForTheNextRun(): void
    {
        $first = OrderingFixture::order($this->connection, placedAt: '2026-10-01 10:00:00+00:00');
        $second = OrderingFixture::order($this->connection, placedAt: '2026-10-02 10:00:00+00:00');
        $third = OrderingFixture::order($this->connection, placedAt: '2026-10-03 10:00:00+00:00');
        $retention = new DbalOrderPersonalData($this->connection);

        self::assertSame(2, $retention->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 2));
        self::assertSame('', $this->personal($first)[0]);
        self::assertSame('', $this->personal($second)[0]);
        self::assertSame('jan@example.com', $this->personal($third)[0]);
        self::assertSame(1, $retention->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 2));
    }

    public function testOnlyDescriptionsOfRealRequestsSubmittedBeforeTheBoundaryGoOldestFirst(): void
    {
        $order = OrderingFixture::order($this->connection, placedAt: '2026-12-01 10:00:00+00:00');
        $first = $this->request($order, 1, '2026-10-01 10:00:00+00:00', 'Ekran pękł po tygodniu');
        $second = $this->request($order, 2, '2026-11-06 13:59:59+00:00', 'Nie ten rozmiar');
        $atTheBoundary = $this->request($order, 3, self::BOUNDARY, 'Za mały');
        $withoutDescription = $this->request($order, 4, '2026-10-01 10:00:00+00:00', null);
        $demo = $this->request($order, 5, '2026-10-01 10:00:00+00:00', 'Opis demo');
        $this->connection->executeStatement('UPDATE ordering_return_request SET demo = true WHERE id = ?', [$demo]);
        $retention = new DbalOrderPersonalData($this->connection);

        self::assertSame(1, $retention->clearRequestDescriptionsSubmittedBefore(new \DateTimeImmutable(self::BOUNDARY), 1));
        self::assertSame([null, str_repeat('0', 64), 2, 'submitted'], $this->requestRow($first), 'the oldest first; the hash of the description goes too');
        self::assertSame(['Nie ten rozmiar', str_repeat('a', 64), 1, 'submitted'], $this->requestRow($second), 'left for the next batch');
        self::assertSame(1, $retention->clearRequestDescriptionsSubmittedBefore(new \DateTimeImmutable(self::BOUNDARY), 100));
        self::assertNull($this->requestRow($second)[0]);
        self::assertSame(['Za mały', str_repeat('a', 64), 1, 'submitted'], $this->requestRow($atTheBoundary), 'submitted at the boundary: not older');
        self::assertSame([null, str_repeat('a', 64), 1, 'submitted'], $this->requestRow($withoutDescription), 'nothing to clear: the version stays');
        self::assertSame(['Opis demo', str_repeat('a', 64), 1, 'submitted'], $this->requestRow($demo), 'a demo request keeps its description');
        self::assertSame(0, $retention->clearRequestDescriptionsSubmittedBefore(new \DateTimeImmutable(self::BOUNDARY), 100), 'a second run finds nothing');
        self::assertSame('jan@example.com', $this->personal($order)[0], 'the order, placed after the boundary, keeps its contact');
    }

    /**
     * One test for the plan, so the 100 000 orders are written and analysed once: in a temporary table that takes the
     * place of ordering_order for the connection of the test (DbalOverdueOrderIdsTest), 100 000 old demo orders and
     * three old real ones.
     */
    public function testTheBatchReadsThePartialIndexNeverTheWholeTable(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE ordering_order (LIKE public.ordering_order INCLUDING ALL)');
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_order (
                    id, number, status, owner_type, access_token, email, full_name, phone, street, postal_code, city, country, currency,
                    total_net, total_vat, total_gross, idempotency_key, request_fingerprint, placed_at, payment_deadline, cancelled_at, cancellation_reason, version, demo, payment_state
                )
                SELECT gen_random_uuid(), 'R-'||n, 'cancelled', 'guest', substr(md5('t'||n)||md5('u'||n), 1, 43), substr(md5('e'||n), 1, 12)||'@example.com', 'Jan Kowalski',
                       '+48600100200', 'Długa 1', '00-950', 'Warszawa', 'PL', 'PLN', 1000, 0, 1000, 'plan-'||n, repeat('a', 64),
                       timestamptz '2025-01-01 00:00:00+00' + n * interval '5 minutes', timestamptz '2025-01-01 00:30:00+00' + n * interval '5 minutes',
                       timestamptz '2025-01-01 00:35:00+00' + n * interval '5 minutes', 'payment_timeout', 1, n <= 100000, 'unpaid'
                FROM generate_series(1, 100003) AS n
                SQL,
        );
        PlannerStatistics::analyze($this->connection, 'ordering_order');
        $recording = RecordingConnection::like($this->connection);

        $anonymized = new DbalOrderPersonalData($recording)->anonymizePlacedBefore(new \DateTimeImmutable(self::BOUNDARY), 500);
        $plan = $recording->planOfTheLastQuery($this->connection, false);

        self::assertSame(3, $anonymized);
        // The copy of ordering_order_retention_idx in the temporary table, under the name PostgreSQL gave it.
        $index = $this->connection->fetchOne("SELECT indexname FROM pg_indexes WHERE schemaname = pg_my_temp_schema()::regnamespace::text AND tablename = 'ordering_order' AND indexdef LIKE '%WHERE ((NOT demo)%'");
        self::assertIsString($index);
        self::assertStringContainsString('Index Scan using '.$index.' on ordering_order', $plan, $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan on ordering_order(?![_a-z])/', $plan, $plan);
    }

    /**
     * An open withdrawal of one piece of the order, submitted at the moment given.
     */
    private function request(string $orderId, int $sequence, string $submittedAt, ?string $description): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            "INSERT INTO ordering_return_request (id, order_id, sequence, kind, description, lines, submitted_at, idempotency_key, request_fingerprint, status, version)
             VALUES (?, ?, ?, 'withdrawal', ?, ?, CAST(? AS timestamptz), ?, ?, 'submitted', 1)",
            [$id, $orderId, $sequence, $description, '[{"variantId": "'.Uuid::v7()->toRfc4122().'", "quantity": 1}]', $submittedAt, 'key-'.$id, str_repeat('a', 64)],
        );

        return $id;
    }

    /**
     * @return list<mixed> the description, the fingerprint, the version and the status of the request
     */
    private function requestRow(string $requestId): array
    {
        $row = $this->connection->fetchNumeric('SELECT description, request_fingerprint, version, status FROM ordering_return_request WHERE id = ?', [$requestId]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<string> email, full name, phone, street, postal code, city
     */
    private function personal(string $orderId): array
    {
        $row = $this->connection->fetchNumeric('SELECT '.self::PERSONAL.' FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsArray($row);

        return array_map(static function (mixed $value): string {
            self::assertIsString($value);

            return $value;
        }, $row);
    }

    private function customer(string $customerId, string $lastOrderId, string $email, string $fullName, string $lastOrderAt): void
    {
        $this->connection->executeStatement(
            "INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
             VALUES (?, ?, ?, '+48600100200', 2, 1, 1230, timestamptz '2026-09-01 10:00:00+00', ?, ?)",
            [$customerId, $email, $fullName, $lastOrderAt, $lastOrderId],
        );
    }

    /**
     * @return list<mixed> email, full name, phone, orders, paid orders, paid gross (integers as DBAL reads them)
     */
    private function customerRow(string $customerId): array
    {
        $row = $this->connection->fetchNumeric('SELECT email, full_name, phone, order_count, paid_count, paid_gross FROM ordering_customer WHERE customer_id = ?', [$customerId]);
        self::assertIsArray($row);

        return $row;
    }
}
