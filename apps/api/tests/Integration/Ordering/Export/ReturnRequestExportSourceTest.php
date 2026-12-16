<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Export;

use App\Ordering\UI\Http\Export\ReturnRequestExportQuery;
use App\Ordering\UI\Http\Export\ReturnRequestExportSource;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The export of the list of the return and complaint requests (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4)
 * on shop_test (rolled back after each test, with no other request): the keyset on (submitted_at, id) in the order of
 * the list (the waiting requests oldest first, any other filter newest first), and no request submitted after the start
 * of the job.
 */
final class ReturnRequestExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';

    private Connection $connection;
    private ReturnRequestExportSource $source;
    private string $order;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new ReturnRequestExportSource($bus);
        BackofficeOrderFixture::noOrders($this->connection);
        $this->order = BackofficeOrderFixture::order($this->connection, 'delivered', '2026-11-05 12:00:00+00:00', 'R-100001', quantities: [2, 3]);
    }

    public function testTheHeaderAndTheRowsOfAWaitingAndARejectedRequest(): void
    {
        self::assertSame(['zamowienie', 'numer', 'rodzaj', 'powod', 'sztuk', 'status', 'zgloszone', 'rozpatrzone', 'id_zgloszenia'], $this->source->header());
        $waiting = $this->request(1, 'withdrawal', null, '2026-11-10 10:00:00+00:00', [2, 3]);
        $rejected = $this->request(2, 'complaint', 'not_as_described', '2026-11-11 10:00:00+00:00', [1], ['2026-11-12 09:00:00+00:00', 'Towar używany']);

        self::assertSame([
            ['R-100001', 'R-100001/2', 'Reklamacja', 'Niezgodny z opisem', 1, 'Odrzucone', '2026-11-11 11:00:00', '2026-11-12 10:00:00', $rejected],
            ['R-100001', 'R-100001/1', 'Zwrot', null, 5, 'Zgłoszone', '2026-11-10 11:00:00', null, $waiting],
        ], $this->rows(new ReturnRequestExportQuery()));
    }

    public function testTheFiltersApply(): void
    {
        $waitingReturn = $this->request(1, 'withdrawal', 'changed_mind', '2026-11-10 10:00:00+00:00');
        $waitingComplaint = $this->request(2, 'complaint', 'damaged', '2026-11-11 10:00:00+00:00');
        $rejectedReturn = $this->request(3, 'withdrawal', null, '2026-11-12 10:00:00+00:00', decision: ['2026-11-13 09:00:00+00:00', 'Za późno']);

        self::assertSame([$rejectedReturn, $waitingComplaint, $waitingReturn], $this->ids(new ReturnRequestExportQuery()));
        self::assertSame([$waitingReturn, $waitingComplaint], $this->ids(new ReturnRequestExportQuery(status: 'submitted')));
        self::assertSame([$rejectedReturn], $this->ids(new ReturnRequestExportQuery(status: 'rejected')));
        self::assertSame([], $this->ids(new ReturnRequestExportQuery(status: 'accepted')));
        self::assertSame([$waitingComplaint], $this->ids(new ReturnRequestExportQuery(kind: 'complaint')));
        self::assertSame([$rejectedReturn, $waitingReturn], $this->ids(new ReturnRequestExportQuery(kind: 'withdrawal')));
        self::assertSame([$waitingReturn], $this->ids(new ReturnRequestExportQuery(status: 'submitted', kind: 'withdrawal')));
    }

    public function testTheCustomerFilterTakesTheRequestsOfTheOrdersOfTheAccountOnly(): void
    {
        $guest = $this->request(1, 'withdrawal', null, '2026-11-10 10:00:00+00:00');
        $this->order = BackofficeOrderFixture::order($this->connection, 'delivered', '2026-11-06 12:00:00+00:00', 'R-100002', customerId: 'kc-anna');
        $first = $this->request(1, 'withdrawal', null, '2026-11-11 10:00:00+00:00');
        $this->order = BackofficeOrderFixture::order($this->connection, 'delivered', '2026-11-07 12:00:00+00:00', 'R-100003', customerId: 'kc-anna');
        $second = $this->request(1, 'complaint', 'damaged', '2026-11-12 10:00:00+00:00');
        $this->order = BackofficeOrderFixture::order($this->connection, 'delivered', '2026-11-08 12:00:00+00:00', 'R-100004', customerId: 'kc-other');
        $this->request(1, 'withdrawal', null, '2026-11-13 10:00:00+00:00');

        self::assertSame([$second, $first], $this->ids(new ReturnRequestExportQuery(customerId: 'kc-anna'), 1));
        self::assertSame([$second], $this->ids(new ReturnRequestExportQuery(kind: 'complaint', customerId: 'kc-anna')));
        self::assertSame([], $this->ids(new ReturnRequestExportQuery(customerId: 'kc-none')));
        self::assertNotContains($guest, $this->ids(new ReturnRequestExportQuery(customerId: 'kc-anna')));
        self::assertSame(['Klient: kc-anna'], $this->source->describe(new ReturnRequestExportQuery(customerId: 'kc-anna')));
    }

    public function testThePagesFollowTheOrderOfTheList(): void
    {
        $first = $this->request(1, 'withdrawal', null, '2026-11-01 10:00:00+00:00');
        $tieA = $this->request(2, 'withdrawal', null, '2026-11-02 10:00:00+00:00');
        $tieB = $this->request(3, 'withdrawal', null, '2026-11-02 10:00:00+00:00');
        [$tieLow, $tieHigh] = strcmp($tieA, $tieB) < 0 ? [$tieA, $tieB] : [$tieB, $tieA];
        $last = $this->request(4, 'withdrawal', null, '2026-11-03 10:00:00+00:00');

        self::assertSame([$first, $tieLow, $tieHigh, $last], $this->ids(new ReturnRequestExportQuery(status: 'submitted'), 1), 'the queue, oldest first');
        self::assertSame([$last, $tieHigh, $tieLow, $first], $this->ids(new ReturnRequestExportQuery(), 3), 'otherwise newest first');
        self::assertSame([$last, $tieHigh, $tieLow, $first], $this->ids(new ReturnRequestExportQuery(), 4));
    }

    public function testARequestSubmittedAfterTheStartIsNotExportedAndADecidedOneOnce(): void
    {
        $a = $this->request(1, 'withdrawal', null, '2026-11-01 10:00:00+00:00');
        $b = $this->request(2, 'withdrawal', null, '2026-11-02 10:00:00+00:00');
        $c = $this->request(3, 'withdrawal', null, '2026-11-03 10:00:00+00:00');
        $atTheStart = $this->request(4, 'withdrawal', null, self::STARTED_AT);
        $this->request(5, 'withdrawal', null, '2026-12-01 12:00:01+00:00');
        $filters = new ReturnRequestExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([$atTheStart, $c], array_column($page->rows, 8));
        self::assertFalse($page->ended);
        $this->request(6, 'withdrawal', null, '2026-12-01 12:30:00+00:00');
        // A decision changes the status only: the request keeps its place and is not read again.
        $this->connection->update('ordering_return_request', ['status' => 'rejected', 'decided_at' => '2026-12-01 12:40:00+00:00', 'decided_by_staff_id' => 'kc-staff-1', 'decided_by_username' => 'anna', 'rejection_reason' => 'Za późno'], ['id' => $c]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([$b, $a], array_column($rest->rows, 8));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testThePagesEndWhenTheRequestsEndExactlyAtThePageSize(): void
    {
        $a = $this->request(1, 'withdrawal', null, '2026-11-01 10:00:00+00:00');
        $b = $this->request(2, 'withdrawal', null, '2026-11-02 10:00:00+00:00');
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page(new ReturnRequestExportQuery(), null, $startedAt, 2);

        self::assertSame([$b, $a], array_column($page->rows, 8));
        self::assertTrue($page->ended, 'one more than the limit tells the end');
        self::assertSame([], $this->source->page(new ReturnRequestExportQuery(), null, new \DateTimeImmutable('2026-01-01'), 2)->rows);
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame([], $this->source->describe(new ReturnRequestExportQuery()));
        self::assertSame(['Status: Zgłoszone'], $this->source->describe(new ReturnRequestExportQuery(status: 'submitted')));
        self::assertSame(['Status: Przyjęte', 'Rodzaj: Reklamacja'], $this->source->describe(new ReturnRequestExportQuery('accepted', 'complaint')));
        self::assertSame(['Rodzaj: Zwrot'], $this->source->describe(new ReturnRequestExportQuery(kind: 'withdrawal')));
    }

    /**
     * A waiting request, or a rejected one when $decision (the moment and the reason) is given.
     *
     * @param list<int>                  $quantities
     * @param array{string, string}|null $decision
     *
     * @return string the request id
     */
    private function request(int $sequence, string $kind, ?string $reason, string $submittedAt, array $quantities = [1], ?array $decision = null): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('ordering_return_request', [
            'id' => $id,
            'order_id' => $this->order,
            'sequence' => $sequence,
            'kind' => $kind,
            'reason' => $reason,
            'lines' => json_encode(array_map(static fn (int $quantity): array => ['variantId' => Uuid::v7()->toRfc4122(), 'quantity' => $quantity], $quantities), \JSON_THROW_ON_ERROR),
            'submitted_at' => $submittedAt,
            'idempotency_key' => 'key-'.$id,
            'request_fingerprint' => str_repeat('a', 64),
            'status' => null === $decision ? 'submitted' : 'rejected',
            'decided_at' => $decision[0] ?? null,
            'decided_by_staff_id' => null === $decision ? null : 'kc-staff-1',
            'decided_by_username' => null === $decision ? null : 'anna',
            'rejection_reason' => $decision[1] ?? null,
            'version' => 1,
        ]);

        return $id;
    }

    /**
     * @return list<mixed> the ids of the requests of every page, in their order
     */
    private function ids(ReturnRequestExportQuery $filters, int $limit = 10): array
    {
        return array_column($this->rows($filters, $limit), 8);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(ReturnRequestExportQuery $filters, int $limit = 10): array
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
