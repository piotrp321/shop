<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalBackofficeReturnRequestReader;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The pages of the list of the requests of the panel (docs/features/post-sale/spec.md, R8), planned on 20 000 requests
 * in which the open ones are a small share (2 %), as in a shop: each page is read through its index, in its order,
 * without a sort.
 *
 * The requests are in a temporary table that takes the place of ordering_return_request for the connection of the
 * test (a copy of its definition with its indexes, analysed), so the table of the test database is not filled with rows
 * that the rollback leaves behind as garbage.
 */
final class ReturnRequestListPlanTest extends KernelTestCase
{
    private const int REQUESTS = 20_000;

    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('CREATE TEMP TABLE ordering_return_request (LIKE public.ordering_return_request INCLUDING ALL)');
        $this->nameTheIndexesLikeTheOnesOfTheTable();
        $this->fill();
        $this->connection->executeStatement('ANALYZE ordering_return_request');
    }

    /**
     * @return iterable<string, array{?ReturnRequestStatus, ?ReturnRequestKind, bool, string}>
     */
    public static function pages(): iterable
    {
        yield 'the queue, oldest first' => [ReturnRequestStatus::Submitted, null, false, 'ordering_return_request_status_submitted_idx'];
        yield 'the next page of the queue' => [ReturnRequestStatus::Submitted, null, true, 'ordering_return_request_status_submitted_idx'];
        yield 'the queue of a kind' => [ReturnRequestStatus::Submitted, ReturnRequestKind::Complaint, false, 'ordering_return_request_status_submitted_idx'];
        // Half of the requests: either index serves it in its order, the one without the status filtering on the way.
        yield 'the decided ones of a status, newest first' => [ReturnRequestStatus::Accepted, null, false, 'ordering_return_request_(status_)?submitted_idx'];
        yield 'all, newest first' => [null, null, false, 'ordering_return_request_submitted_idx'];
        yield 'the next page of all' => [null, null, true, 'ordering_return_request_submitted_idx'];
        yield 'all of a kind' => [null, ReturnRequestKind::Withdrawal, false, 'ordering_return_request_submitted_idx'];
    }

    #[DataProvider('pages')]
    public function testEveryPageIsServedByItsIndexWithoutASort(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, bool $next, string $index): void
    {
        $recording = RecordingConnection::like($this->connection);
        $reader = new DbalBackofficeReturnRequestReader($recording, new BoundedCounter($recording));
        $ascending = ReturnRequestStatus::Submitted === $status;
        $after = $next ? BackofficeReturnRequestCursor::after(new ListedReturnRequest('0192f0c4-7c1a-7c4e-9a6e-000000005000', '0192f0c4-7c1a-7c4e-9a6e-000000000001', 'R-100001', 1, 'withdrawal', null, 'submitted', new \DateTimeImmutable('2026-01-15 00:00:00+00:00'), 1), $ascending) : null;

        $reader->page($status, $kind, $after, 26);
        $plan = $recording->planOfTheLastQuery($this->connection);

        self::assertMatchesRegularExpression('/ using '.$index.' on ordering_return_request r /', $plan, $plan);
        self::assertStringNotContainsString('Sort', $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan on ordering_return_request(?![_a-z])/', $plan, $plan);
    }

    /**
     * The search by number (docs/features/post-sale/spec.md, R8) goes from the unique number of the order to the requests
     * of that order by its index, with or without a status: never a walk along the order of the list. The orders of the
     * requests are in a temporary table, like the requests, so the planner sees as many orders as requests.
     */
    #[DataProvider('searches')]
    public function testTheSearchByNumberReadsTheRequestsOfTheOrderByItsIndex(?ReturnRequestStatus $status, string $q): void
    {
        $this->ordersOfTheRequests();
        $recording = RecordingConnection::like($this->connection);
        $reader = new DbalBackofficeReturnRequestReader($recording, new BoundedCounter($recording));

        $reader->page($status, null, null, 26, null, ReturnRequestSearch::parse($q));
        // The planner on its own statistics: the few requests of one order are sorted, which is right here.
        $plan = $recording->planOfTheLastQuery($this->connection, false);

        self::assertMatchesRegularExpression('/ using ordering_order_number_\w+ on ordering_order o\s/', $plan, $plan);
        self::assertMatchesRegularExpression('/ using ordering_return_request_order_\w+ on ordering_return_request r\s/', $plan, $plan);
        self::assertDoesNotMatchRegularExpression('/(Seq Scan|submitted_idx) on ordering_return_request r\s/', $plan, $plan);
    }

    /**
     * @return iterable<string, array{?ReturnRequestStatus, string}>
     */
    public static function searches(): iterable
    {
        yield 'the requests of an order' => [null, 'R-100001'];
        yield 'one request' => [null, 'r-100001/2'];
        yield 'the waiting requests of an order' => [ReturnRequestStatus::Submitted, 'R-100001'];
    }

    /**
     * The pages of the export (E4 of docs/features/csv-transfer/spec.md) are the pages of the list with the bound of the
     * start of the job: the bound is one more condition on the index scan, never a sort or a scan of the table.
     */
    #[DataProvider('pages')]
    public function testEveryPageOfTheExportIsServedByItsIndexWithoutASort(?ReturnRequestStatus $status, ?ReturnRequestKind $kind, bool $next, string $index): void
    {
        $recording = RecordingConnection::like($this->connection);
        $reader = new DbalBackofficeReturnRequestReader($recording, new BoundedCounter($recording));
        $ascending = ReturnRequestStatus::Submitted === $status;
        $after = $next ? BackofficeReturnRequestCursor::after(new ListedReturnRequest('0192f0c4-7c1a-7c4e-9a6e-000000005000', '0192f0c4-7c1a-7c4e-9a6e-000000000001', 'R-100001', 1, 'withdrawal', null, 'submitted', new \DateTimeImmutable('2026-01-15 00:00:00+00:00'), 1), $ascending) : null;

        $reader->page($status, $kind, $after, 501, new \DateTimeImmutable('2026-02-01 12:00:00+00:00'));
        $plan = $recording->planOfTheLastQuery($this->connection);

        self::assertMatchesRegularExpression('/ using '.$index.' on ordering_return_request r /', $plan, $plan);
        self::assertStringNotContainsString('Sort', $plan);
        self::assertDoesNotMatchRegularExpression('/Seq Scan on ordering_return_request(?![_a-z])/', $plan, $plan);
    }

    /**
     * The copy names its indexes after its columns: every index of the copy takes the name of the index of the table
     * with the same definition.
     */
    private function nameTheIndexesLikeTheOnesOfTheTable(): void
    {
        /** @var array<string, string> $renames */
        $renames = $this->connection->fetchAllKeyValue(
            <<<'SQL'
                SELECT t.indexname, p.indexname
                FROM pg_indexes p
                JOIN pg_indexes t ON regexp_replace(t.indexdef, '^.* USING ', '') = regexp_replace(p.indexdef, '^.* USING ', '')
                WHERE p.schemaname = 'public' AND p.tablename = 'ordering_return_request'
                  AND t.schemaname = pg_my_temp_schema()::regnamespace::text AND t.tablename = 'ordering_return_request'
                  AND t.indexname <> p.indexname
                SQL,
        );
        foreach ($renames as $copy => $name) {
            $this->connection->executeStatement(\sprintf('ALTER INDEX pg_temp.%s RENAME TO %s', $copy, $name));
        }
    }

    /**
     * One order for each request, R-100001 the first; the table of the test database stays untouched, as for the requests.
     */
    private function ordersOfTheRequests(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE ordering_order (LIKE public.ordering_order INCLUDING ALL)');
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_order (
                    id, number, status, owner_type, access_token, email, full_name, phone, street, postal_code, city, country, currency,
                    total_net, total_vat, total_gross, idempotency_key, request_fingerprint, placed_at, payment_deadline, paid_at, payment_id,
                    shipped_at, delivered_at, payment_state, version
                )
                SELECT r.order_id, 'R-'||(100000 + row_number() OVER (ORDER BY r.submitted_at)), 'delivered', 'guest', md5(r.order_id::text),
                       'jan@example.com', 'Jan Kowalski', '+48600100200', 'Długa 1', '00-950', 'Warszawa', 'PL', 'PLN', 1000, 0, 1000,
                       'plan-'||r.order_id, repeat('a', 64), r.submitted_at - interval '10 days', r.submitted_at - interval '9 days',
                       r.submitted_at - interval '10 days', gen_random_uuid(), r.submitted_at - interval '8 days', r.submitted_at - interval '7 days',
                       'paid', 1
                FROM ordering_return_request r
                SQL,
        );
        $this->connection->executeStatement('ANALYZE ordering_order');
    }

    /**
     * One request every 3 minutes from the first of January, of 20 000 orders: every fiftieth open, the rest accepted or
     * rejected; every third a complaint.
     */
    private function fill(): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_return_request (
                    id, order_id, sequence, kind, reason, description, demo, lines, submitted_at, idempotency_key, request_fingerprint,
                    status, decided_at, decided_by_staff_id, decided_by_username, rejection_reason, return_id, version
                )
                SELECT gen_random_uuid(), gen_random_uuid(), 1, s.kind, CASE WHEN s.kind = 'complaint' THEN 'damaged' END,
                       CASE WHEN s.kind = 'complaint' THEN 'Ekran pękł po tygodniu' END, false,
                       jsonb_build_array(jsonb_build_object('variantId', gen_random_uuid(), 'quantity', 1)),
                       timestamptz '2026-01-01 00:00:00+00' + n * interval '3 minutes', 'plan-'||n, repeat('a', 64), s.status,
                       CASE WHEN s.status <> 'submitted' THEN timestamptz '2026-01-02 00:00:00+00' + n * interval '3 minutes' END,
                       CASE WHEN s.status <> 'submitted' THEN 'staff-1' END,
                       CASE WHEN s.status <> 'submitted' THEN 'anna' END,
                       CASE WHEN s.status = 'rejected' THEN 'Towar używany' END,
                       CASE WHEN s.status = 'accepted' THEN gen_random_uuid() END,
                       CASE WHEN s.status = 'submitted' THEN 1 ELSE 2 END
                FROM generate_series(1, :requests) AS n
                CROSS JOIN LATERAL (SELECT
                    CASE WHEN n % 50 = 0 THEN 'submitted' WHEN n % 2 = 0 THEN 'accepted' ELSE 'rejected' END AS status,
                    CASE WHEN n % 3 = 0 THEN 'complaint' ELSE 'withdrawal' END AS kind) s
                SQL,
            ['requests' => self::REQUESTS],
        );
    }
}
