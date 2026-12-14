<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Export;

use App\Ordering\UI\Http\Export\OrderExportQuery;
use App\Ordering\UI\Http\Export\OrderExportSource;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the order list (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled back after
 * each test, with no other order in the transaction): the keyset on (placed_at, id) in the direction of the sort by
 * placement, newest first for any other sort, the due date for the refunds, and no order placed after the start of the job.
 */
final class OrderExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';

    private Connection $connection;
    private OrderExportSource $source;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new OrderExportSource($bus);
        BackofficeOrderFixture::noOrders($this->connection);
    }

    public function testTheHeaderAndARowOfAnOrderWithAndWithoutAPendingRefund(): void
    {
        self::assertSame(['numer', 'zlozone', 'status', 'email', 'klient', 'wartosc_brutto', 'waluta', 'sztuk', 'zwrot_kwota', 'zwrot_termin', 'platnosc', 'dostawa', 'id_zamowienia'], $this->source->header());
        $returned = BackofficeOrderFixture::order($this->connection, 'returned', '2026-11-05 10:00:00+00:00', 'R-100001', email: 'anna@example.com', quantities: [2, 3], refundDueAt: '2026-11-19 11:00:00+00:00', fullName: 'Anna Nowak');
        $paid = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-04 10:00:00+00:00', 'R-100002');

        self::assertSame([
            ['R-100001', '2026-11-05 11:00:00', 'Zwrócone', 'anna@example.com', 'Anna Nowak', '50,00', 'PLN', 5, '50,00', '2026-11-19 12:00:00', 'Zwrot do wykonania', null, $returned],
            ['R-100002', '2026-11-04 11:00:00', 'Opłacone', 'jan@example.com', 'Jan Kowalski', '10,00', 'PLN', 1, null, null, 'Opłacone', null, $paid],
        ], $this->rows(new OrderExportQuery()));
    }

    public function testThePagesFollowTheSortByPlacementAndOtherSortsAreNewestFirst(): void
    {
        $first = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-01 10:00:00+00:00', 'R-100001', quantities: [5]);
        $tieLow = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-02 10:00:00+00:00', 'R-100002', orderId: '0192f0c4-7c1a-7c4e-9a6e-000000000001');
        $tieHigh = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-02 10:00:00+00:00', 'R-100003', orderId: '0192f0c4-7c1a-7c4e-9a6e-000000000002');
        $last = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-03 10:00:00+00:00', 'R-100004', quantities: [9]);

        self::assertSame([$first, $tieLow, $tieHigh, $last], $this->ids(new OrderExportQuery(sort: 'placedAt'), 1));
        self::assertSame([$last, $tieHigh, $tieLow, $first], $this->ids(new OrderExportQuery(sort: '-placedAt'), 3));
        self::assertSame([$last, $tieHigh, $tieLow, $first], $this->ids(new OrderExportQuery(sort: 'total'), 2), 'not by the amount');
        self::assertSame([$last, $tieHigh, $tieLow, $first], $this->ids(new OrderExportQuery(), 4));
    }

    public function testAnOrderPlacedAfterTheStartIsNotExportedAndAChangedOneOnce(): void
    {
        $a = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-01 10:00:00+00:00', 'R-100001');
        $b = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-02 10:00:00+00:00', 'R-100002');
        $c = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-03 10:00:00+00:00', 'R-100003');
        $atTheStart = BackofficeOrderFixture::order($this->connection, 'new', self::STARTED_AT, 'R-100098');
        BackofficeOrderFixture::order($this->connection, 'new', '2026-12-01 12:00:01+00:00', 'R-100099');
        $filters = new OrderExportQuery(sort: 'placedAt');
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([$a, $b], array_column($page->rows, 12));
        self::assertFalse($page->ended);
        BackofficeOrderFixture::order($this->connection, 'new', '2026-12-01 12:30:00+00:00', 'R-100100');
        $this->connection->update('ordering_order', ['status' => 'shipped', 'shipped_at' => '2026-11-04 10:00:00+00:00'], ['id' => $a]);
        $this->connection->update('ordering_order', ['status' => 'shipped', 'shipped_at' => '2026-11-04 10:00:00+00:00'], ['id' => $c]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([[$c, 'Wysłane'], [$atTheStart, 'Czeka na płatność']], array_map(static fn (array $row): array => [$row[12], $row[2]], $rest->rows));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testTheFiltersOfTheListApply(): void
    {
        $shipped = BackofficeOrderFixture::order($this->connection, 'shipped', '2026-11-03 10:00:00+00:00', 'R-100001');
        BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-04 10:00:00+00:00', 'R-100002');
        $customer = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-05 10:00:00+00:00', 'R-100003', customerId: 'kc-customer-1');
        $laterDue = BackofficeOrderFixture::order($this->connection, 'returned', '2026-11-01 10:00:00+00:00', 'R-100004', refundDueAt: '2026-12-20 10:00:00+00:00');
        $overdue = BackofficeOrderFixture::order($this->connection, 'cancelled_by_staff', '2026-11-02 10:00:00+00:00', 'R-100005', refundDueAt: '2026-11-16 10:00:00+00:00');

        self::assertSame([$shipped], $this->ids(new OrderExportQuery(status: 'shipped')));
        self::assertSame([$customer], $this->ids(new OrderExportQuery(customerId: 'kc-customer-1')));
        self::assertSame([$shipped], $this->ids(new OrderExportQuery(q: 'R-100001')));
        self::assertSame([$overdue, $laterDue], $this->ids(new OrderExportQuery(refund: 'pending'), 1), 'the nearest due date first');
        self::assertSame([$overdue], $this->ids(new OrderExportQuery(refund: 'overdue')), 'due before the start of the job');
        self::assertSame([$shipped, $overdue], $this->ids(new OrderExportQuery(placedFrom: '2026-11-02', placedTo: '2026-11-03')));
        self::assertSame([$overdue, $laterDue], $this->ids(new OrderExportQuery(payment: 'refund_pending'), 1));
        $courier = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-06 10:00:00+00:00', 'R-100006', deliveryMethodId: '0192f0c4-7c1a-7c4e-9a6e-0000000000c1', deliveryMethodName: 'Kurier');
        self::assertSame([$courier], $this->ids(new OrderExportQuery(deliveryMethodId: '0192F0C4-7C1A-7C4E-9A6E-0000000000C1')));
        self::assertSame('Kurier', $this->rows(new OrderExportQuery(deliveryMethodId: '0192f0c4-7c1a-7c4e-9a6e-0000000000c1'))[0][11]);
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame(
            ['Status: Wysłane', 'Zwroty: po terminie', 'Szukaj: jan', 'Złożone od: 2026-11-01', 'Złożone do: 2026-11-30', 'Klient: kc-customer-1'],
            $this->source->describe(new OrderExportQuery(status: 'shipped', refund: 'overdue', q: 'jan', placedFrom: '2026-11-01', placedTo: '2026-11-30', customerId: 'kc-customer-1')),
        );
        self::assertSame(['Zwroty: do wykonania'], $this->source->describe(new OrderExportQuery(refund: 'pending')));
        self::assertSame(['Płatność: Częściowo zwrócone', 'Metoda dostawy: 0192f0c4-7c1a-7c4e-9a6e-0000000000c1'], $this->source->describe(new OrderExportQuery(payment: 'partially_refunded', deliveryMethodId: '0192f0c4-7c1a-7c4e-9a6e-0000000000c1')));
        self::assertSame([], $this->source->describe(new OrderExportQuery(sort: 'total')));
    }

    /**
     * @return list<mixed> the ids of the orders of every page, in their order
     */
    private function ids(OrderExportQuery $filters, int $limit = 10): array
    {
        return array_column($this->rows($filters, $limit), 12);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(OrderExportQuery $filters, int $limit = 10): array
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
}
