<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment\Export;

use App\Payment\UI\Http\Export\PaymentRefundExportQuery;
use App\Payment\UI\Http\Export\PaymentRefundExportSource;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Integration\Payment\StoredPaymentFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The export of the refunds of payments (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled
 * back after each test, with no other payment): the keyset of the list of the state, (refund_required_at, id) oldest first
 * for the pending refunds, (refund_completed_at, id) newest first for the completed ones, and no refund required after the
 * start of the job.
 */
final class PaymentRefundExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-01 12:00:00+00:00';

    private Connection $connection;
    private PaymentRefundExportSource $source;
    private string $order;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->connection = $entityManager->getConnection();
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new PaymentRefundExportSource($bus);
        StoredPaymentFixture::noPayments($this->connection);
        $this->order = BackofficeOrderFixture::order($this->connection, 'cancelled', '2026-11-05 12:00:00+00:00', '700001');
    }

    public function testTheHeaderAndTheRowsOfAPendingAndACompletedRefund(): void
    {
        self::assertSame(['zamowienie', 'dostawca', 'kwota', 'waluta', 'powod', 'do_zwrotu_od', 'wykonany', 'id_zwrotu'], $this->source->header());
        $pending = $this->refund($this->order, ['order_cancelled', '2026-11-05 13:00:00+00:00']);
        $unknownOrder = $this->refund(Uuid::v7()->toRfc4122(), ['paid_after_deadline', '2026-11-05 13:30:00+00:00']);
        $this->connection->update('payment_payment', ['provider' => 'demo-card'], ['id' => $unknownOrder]);
        $completed = $this->refund($this->order, ['duplicate', '2026-11-05 14:00:00+00:00'], ['2026-11-06 09:00:00+00:00', 'anna', 'Przelew']);

        self::assertSame([
            ['700001', 'Szybki przelew (demo)', '12,30', 'PLN', 'Zapłacono po anulowaniu', '2026-11-05 14:00:00', null, $pending],
            [null, 'Karta płatnicza (demo)', '12,30', 'PLN', 'Zapłacono po terminie', '2026-11-05 14:30:00', null, $unknownOrder],
        ], $this->rows(new PaymentRefundExportQuery()));
        self::assertSame([
            ['700001', 'Szybki przelew (demo)', '12,30', 'PLN', 'Podwójna płatność', '2026-11-05 15:00:00', '2026-11-06 10:00:00', $completed],
        ], $this->rows(new PaymentRefundExportQuery('completed')));
    }

    public function testThePagesFollowTheOrderOfTheListOfTheState(): void
    {
        $first = $this->refund($this->order, ['duplicate', '2026-11-05 12:00:00+00:00']);
        $tieA = $this->refund($this->order, ['duplicate', '2026-11-05 13:00:00+00:00']);
        $tieB = $this->refund($this->order, ['duplicate', '2026-11-05 13:00:00+00:00']);
        [$tieLow, $tieHigh] = strcmp($tieA, $tieB) < 0 ? [$tieA, $tieB] : [$tieB, $tieA];
        $older = $this->refund($this->order, ['duplicate', '2026-11-04 12:00:00+00:00'], ['2026-11-06 09:00:00+00:00', 'anna', null]);
        $newer = $this->refund($this->order, ['duplicate', '2026-11-05 12:00:00+00:00'], ['2026-11-07 09:00:00+00:00', 'jan', null]);
        $this->payment();

        self::assertSame([$first, $tieLow, $tieHigh], $this->ids(new PaymentRefundExportQuery('pending'), 1));
        self::assertSame([$first, $tieLow, $tieHigh], $this->ids(new PaymentRefundExportQuery(), 2));
        self::assertSame([$newer, $older], $this->ids(new PaymentRefundExportQuery('completed'), 1));
    }

    public function testARefundRequiredAfterTheStartIsNotExportedAndACompletedOneOnce(): void
    {
        $a = $this->refund($this->order, ['duplicate', '2026-11-01 10:00:00+00:00']);
        $b = $this->refund($this->order, ['duplicate', '2026-11-02 10:00:00+00:00']);
        $c = $this->refund($this->order, ['duplicate', '2026-11-03 10:00:00+00:00']);
        $atTheStart = $this->refund($this->order, ['duplicate', self::STARTED_AT]);
        $this->refund($this->order, ['duplicate', '2026-12-01 12:00:01+00:00']);
        $filters = new PaymentRefundExportQuery();
        $startedAt = new \DateTimeImmutable(self::STARTED_AT);

        $page = $this->source->page($filters, null, $startedAt, 2);
        self::assertSame([$a, $b], array_column($page->rows, 7));
        self::assertFalse($page->ended);
        $this->refund($this->order, ['duplicate', '2026-12-01 12:30:00+00:00']);
        // The only change of a refund is its completion: an exported one leaves the pending list and is not read again.
        $this->connection->update('payment_payment', ['refund_completed_at' => '2026-12-01 12:40:00+00:00', 'refund_completed_by_staff_id' => 'kc-staff-1', 'refund_completed_by_username' => 'anna'], ['id' => $a]);
        $rest = $this->source->page($filters, $page->cursor, $startedAt, 2);

        self::assertSame([$c, $atTheStart], array_column($rest->rows, 7));
        self::assertTrue($rest->ended);
        self::assertSame($rest->cursor, $this->source->page($filters, $rest->cursor, $startedAt, 2)->cursor, 'the end stays the end');
    }

    public function testACompletedRefundRequiredAfterTheStartIsNotExported(): void
    {
        $before = $this->refund($this->order, ['duplicate', '2026-11-30 10:00:00+00:00'], ['2026-11-30 11:00:00+00:00', 'anna', null]);
        $this->refund($this->order, ['duplicate', '2026-12-01 12:10:00+00:00'], ['2026-12-01 12:20:00+00:00', 'anna', null]);

        self::assertSame([$before], $this->ids(new PaymentRefundExportQuery('completed')));
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame(['Stan: Do wykonania'], $this->source->describe(new PaymentRefundExportQuery()));
        self::assertSame(['Stan: Wykonane'], $this->source->describe(new PaymentRefundExportQuery('completed')));
    }

    /**
     * @param array{string, string}                   $refund
     * @param array{string, string, string|null}|null $completion
     */
    private function refund(string $orderId, array $refund, ?array $completion = null): string
    {
        return StoredPaymentFixture::payment($this->connection, $orderId, refund: $refund, completion: $completion);
    }

    private function payment(): string
    {
        return StoredPaymentFixture::payment($this->connection, $this->order);
    }

    /**
     * @return list<mixed> the ids of the refunds of every page, in their order
     */
    private function ids(PaymentRefundExportQuery $filters, int $limit = 10): array
    {
        return array_column($this->rows($filters, $limit), 7);
    }

    /**
     * @return list<list<mixed>> the rows of every page
     */
    private function rows(PaymentRefundExportQuery $filters, int $limit = 10): array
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
