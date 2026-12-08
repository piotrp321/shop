<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Export;

use App\Ordering\Application\Query\InvalidBackofficeCustomerCursor;
use App\Ordering\UI\Http\BackofficeCustomerListQuery;
use App\Ordering\UI\Http\Export\CustomerExportQuery;
use App\Ordering\UI\Http\Export\CustomerExportSource;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The export of the customer list (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled back
 * after each test, with no other customer in the transaction): the keyset on the customer id, the search of the list, and
 * no customer whose first order was placed after the start of the job.
 */
final class CustomerExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';

    private Connection $connection;
    private CustomerExportSource $source;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new CustomerExportSource($bus);
        $this->connection->executeStatement('DELETE FROM ordering_customer');
    }

    public function testTheHeaderAndTheRowsOfTheCustomers(): void
    {
        self::assertSame(['email', 'klient', 'zamowienia', 'wartosc_oplaconych', 'waluta', 'ostatnie_zamowienie', 'id_klienta'], $this->source->header());
        $this->summary('kc-b', 'jan@example.com', 'Jan Kowalski', 1, 0, '2026-11-02 10:00:00+00');
        $this->summary('kc-a', 'anna@example.com', 'Anna Nowak', 3, 24_605, '2026-07-05 22:30:00+00');

        self::assertSame([
            ['anna@example.com', 'Anna Nowak', 3, '246,05', 'PLN', '2026-07-06 00:30:00', 'kc-a'],
            ['jan@example.com', 'Jan Kowalski', 1, '0,00', 'PLN', '2026-11-02 11:00:00', 'kc-b'],
        ], $this->rows(new CustomerExportQuery()));
    }

    public function testThePagesFollowTheCustomerId(): void
    {
        // The newest last order, the most orders and the highest value are each another customer's: none of it is the order.
        $this->summary('kc-c', 'c@example.com', 'Bartek', 9, 0, '2026-11-01 10:00:00+00');
        $this->summary('kc-a', 'a@example.com', 'Zofia', 1, 0, '2026-11-03 10:00:00+00');
        $this->summary('kc-d', 'd@example.com', 'Anna', 1, 0, '2026-11-01 10:00:00+00');
        $this->summary('kc-b', 'b@example.com', 'Ewa', 1, 9_000, '2026-11-01 10:00:00+00');

        self::assertSame(['kc-a', 'kc-b', 'kc-c', 'kc-d'], $this->ids(new CustomerExportQuery(), 1));
        self::assertSame(['kc-a', 'kc-b', 'kc-c', 'kc-d'], $this->ids(new CustomerExportQuery(), 3));
        self::assertSame(['kc-a', 'kc-b', 'kc-c', 'kc-d'], $this->ids(new CustomerExportQuery(), 4));
    }

    public function testACustomerFirstOrderingAfterTheStartIsNotExportedAndAChangedOneOnce(): void
    {
        $this->summary('kc-a', 'a@example.com', 'Anna', 1, 0, '2026-11-01 10:00:00+00');
        $this->summary('kc-b', 'b@example.com', 'Bartek', 1, 0, '2026-11-02 10:00:00+00');
        $this->summary('kc-c', 'c@example.com', 'Cezary', 1, 0, '2026-11-03 10:00:00+00');
        $this->summary('kc-d', 'd@example.com', 'Dorota', 1, 0, self::STARTED_AT, firstOrderAt: self::STARTED_AT);
        $this->summary('kc-e', 'e@example.com', 'Ewa', 1, 0, '2026-12-01 12:00:01+00', firstOrderAt: '2026-12-01 12:00:01+00');
        $filters = new CustomerExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame(['kc-a', 'kc-b'], array_column($page->rows, 6));
        self::assertFalse($page->ended);
        $this->summary('kc-0', '0@example.com', 'Olga', 1, 0, '2026-12-01 12:30:00+00', firstOrderAt: '2026-12-01 12:30:00+00');
        $this->summary('kc-f', 'f@example.com', 'Filip', 1, 0, '2026-12-01 12:30:00+00', firstOrderAt: '2026-12-01 12:30:00+00');
        // A new order of a customer already exported and of one not yet exported: the first is not exported again.
        $this->connection->update('ordering_customer', ['order_count' => 2, 'last_order_at' => '2026-12-01 12:40:00+00'], ['customer_id' => 'kc-a']);
        $this->connection->update('ordering_customer', ['order_count' => 2, 'last_order_at' => '2026-12-01 12:40:00+00'], ['customer_id' => 'kc-c']);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([['kc-c', 2], ['kc-d', 1]], array_map(static fn (array $row): array => [$row[6], $row[2]], $rest->rows));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
        self::assertSame(json_decode(json_encode($rest->cursor, \JSON_THROW_ON_ERROR), true), $rest->cursor, 'the cursor is JSON');
    }

    public function testTheSearchOfTheListApplies(): void
    {
        $this->summary('kc-a', 'anna.nowak@example.com', 'Anna Nowak', 1, 0, '2026-11-01 10:00:00+00');
        $this->summary('kc-b', 'jan@example.com', 'Jan NOWAK', 1, 0, '2026-11-01 10:00:00+00');
        $this->summary('kc-c', 'ewa@example.com', 'Ewa Lis', 1, 0, '2026-11-01 10:00:00+00');

        self::assertSame(['kc-a', 'kc-b'], $this->ids(new CustomerExportQuery(q: ' nowak '), 1));
        self::assertSame([], $this->ids(new CustomerExportQuery(q: 'kowalski')));
    }

    public function testTheFiltersAreCheckedByTheRulesOfTheList(): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        \assert($validator instanceof ValidatorInterface);

        self::assertCount(0, $validator->validate(new CustomerExportQuery(q: 'nowak')));
        foreach (['ab', ['nowak'], "now\0ak"] as $q) {
            $violations = $validator->validate(new CustomerExportQuery(q: $q));
            self::assertCount(1, $violations);
            self::assertSame('q', $violations->get(0)->getPropertyPath());
            self::assertSame(BackofficeCustomerListQuery::BAD_TERM, $violations->get(0)->getMessage());
        }
    }

    public function testACursorOfAnotherKindIsRefused(): void
    {
        $this->expectException(InvalidBackofficeCustomerCursor::class);

        $this->source->page(new CustomerExportQuery(), ['after' => ['kc-a']], new \DateTimeImmutable(self::STARTED_AT), 2);
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame(['Szukaj: nowak'], $this->source->describe(new CustomerExportQuery(q: 'nowak')));
        self::assertSame([], $this->source->describe(new CustomerExportQuery()));
    }

    /**
     * @return list<mixed> the ids of the customers of every page, in their order
     */
    private function ids(CustomerExportQuery $filters, int $limit = 10): array
    {
        return array_column($this->rows($filters, $limit), 6);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(CustomerExportQuery $filters, int $limit = 10): array
    {
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);
        $page = $this->source->page($filters, null, $startedAt, max(1, $limit));
        $rows = $page->rows;
        for ($pages = 1; !$page->ended; ++$pages) {
            self::assertLessThan(20, $pages, 'the export ends');
            $page = $this->source->page($filters, $page->cursor, $startedAt, max(1, $limit));
            $rows = [...$rows, ...$page->rows];
        }

        return $rows;
    }

    private function summary(string $customer, string $email, string $fullName, int $orders, int $paidGross, string $lastOrderAt, string $firstOrderAt = '2026-01-01 00:00:00+00'): void
    {
        $this->connection->executeStatement(
            "INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
             VALUES (?, ?, ?, '+48600100200', ?, 0, ?, ?, ?, gen_random_uuid())",
            [$customer, $email, $fullName, $orders, $paidGross, $firstOrderAt, $lastOrderAt],
        );
    }
}
