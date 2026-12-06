<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment\Persistence;

use App\Payment\Application\Query\InvalidPaymentRefundCursor;
use App\Payment\Application\Query\ListOrderPayments;
use App\Payment\Application\Query\ListPaymentRefunds;
use App\Payment\Application\Query\OrderPaymentView;
use App\Payment\Application\Query\PaymentRefundPage;
use App\Payment\Application\Query\PaymentRefundState;
use App\Payment\Application\Query\PaymentRefundView;
use App\Payment\Application\Query\RefundCompletionView;
use App\Payment\Application\Query\RefundView;
use App\Payment\Infrastructure\Backoffice\DbalPaymentRefundQueue;
use App\Payment\Infrastructure\Ordering\QueryBusOrderNumbers;
use App\Payment\Infrastructure\Persistence\Doctrine\ListPaymentRefundsHandler;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Integration\Payment\StoredPaymentFixture;
use App\Tests\Support\RecordingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The refunds of payments and the payments of an order as the panel reads them, and the queue of the dashboard, on
 * shop_test with no other payment (rolled back after each test).
 */
final class PaymentRefundReadersTest extends KernelTestCase
{
    private Connection $connection;
    private string $order;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        StoredPaymentFixture::noPayments($this->connection);
        $this->order = BackofficeOrderFixture::order($this->connection, 'cancelled', '2026-11-05 12:00:00+00:00', '700001');
    }

    public function testThePendingRefundsArePagedOldestFirstWithTheNumbersOfTheirOrders(): void
    {
        $unknownOrder = Uuid::v7()->toRfc4122();
        $second = $this->payment($this->order, refund: ['order_cancelled', '2026-11-05 13:00:00+00:00']);
        $first = $this->payment($unknownOrder, refund: ['paid_after_deadline', '2026-11-05 12:40:00+00:00']);
        $third = $this->payment($this->order, refund: ['duplicate', '2026-11-05 13:00:00+00:00']);
        $this->payment($this->order, refund: ['duplicate', '2026-11-05 11:00:00+00:00'], completion: ['2026-11-06 09:00:00+00:00', 'anna', null]);
        $this->payment($this->order);
        $this->payment($this->order, status: 'failed');

        $page = $this->list(new ListPaymentRefunds(PaymentRefundState::Pending, null, 2));
        self::assertNotNull($page->nextCursor);
        $next = $this->list(new ListPaymentRefunds(PaymentRefundState::Pending, $page->nextCursor, 2));

        // The refunds of the same moment follow the order of their ids (the ids of v7 grow).
        [$secondOfTheMoment, $thirdOfTheMoment] = strcmp($second, $third) < 0 ? [$second, $third] : [$third, $second];
        self::assertSame([$first, $secondOfTheMoment], self::ids($page));
        self::assertEquals(new BoundedCount(3, false), $page->total);
        self::assertEquals(new PaymentRefundView($first, $unknownOrder, null, 'demo-transfer', 1_230, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new RefundView('paid_after_deadline', new \DateTimeImmutable('2026-11-05 12:40:00+00:00'), null)), $page->items[0]);
        self::assertSame('700001', $page->items[1]->orderNumber);
        self::assertSame([$thirdOfTheMoment], self::ids($next));
        self::assertNull($next->nextCursor);
        self::assertNull($next->total);
    }

    public function testTheCompletedRefundsArePagedNewestFirstWithWhoDidThem(): void
    {
        $older = $this->payment($this->order, refund: ['order_cancelled', '2026-11-05 13:00:00+00:00'], completion: ['2026-11-06 09:00:00+00:00', 'anna', 'Przelew zwrotny']);
        $newer = $this->payment($this->order, refund: ['duplicate', '2026-11-05 13:00:00+00:00'], completion: ['2026-11-07 09:00:00+00:00', 'jan', null]);
        $this->payment($this->order, refund: ['duplicate', '2026-11-05 14:00:00+00:00']);

        $page = $this->list(new ListPaymentRefunds(PaymentRefundState::Completed, null, 1));
        self::assertNotNull($page->nextCursor);
        $next = $this->list(new ListPaymentRefunds(PaymentRefundState::Completed, $page->nextCursor, 1));

        self::assertSame([$newer], self::ids($page));
        self::assertEquals(new BoundedCount(2, false), $page->total);
        self::assertSame([$older], self::ids($next));
        self::assertEquals(new RefundCompletionView(new \DateTimeImmutable('2026-11-06 09:00:00+00:00'), 'anna', 'Przelew zwrotny'), $next->items[0]->refund->completion);
        self::assertNull($next->nextCursor);
    }

    public function testACursorOfTheOtherStateIsNoCursor(): void
    {
        $this->payment($this->order, refund: ['duplicate', '2026-11-05 13:00:00+00:00']);
        $this->payment($this->order, refund: ['duplicate', '2026-11-05 14:00:00+00:00']);
        $cursor = $this->list(new ListPaymentRefunds(PaymentRefundState::Pending, null, 1))->nextCursor;
        self::assertNotNull($cursor);

        $this->expectException(InvalidPaymentRefundCursor::class);
        $this->list(new ListPaymentRefunds(PaymentRefundState::Completed, $cursor, 1));
    }

    public function testAnEmptyListCountsNothing(): void
    {
        $page = $this->list(new ListPaymentRefunds(PaymentRefundState::Completed));

        self::assertEquals(new PaymentRefundPage([], null, new BoundedCount(0, false)), $page);
    }

    public function testThePagesAndTheQueueReadThePartialIndexesInTheirOrder(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->payment($this->order, refund: ['duplicate', '2026-11-05 13:00:00+00:00']);
            $this->payment($this->order, refund: ['duplicate', '2026-11-05 13:00:00+00:00'], completion: ['2026-11-06 09:00:00+00:00', 'anna', null]);
        }
        $this->connection->executeStatement('ANALYZE payment_payment');
        $recording = RecordingConnection::like($this->connection);
        $handler = new ListPaymentRefundsHandler($recording, new BoundedCounter($recording), $this->orderNumbers());
        $plans = [];
        foreach (PaymentRefundState::cases() as $state) {
            $cursor = $handler(new ListPaymentRefunds($state, null, 1))->nextCursor;
            self::assertNotNull($cursor);
            $handler(new ListPaymentRefunds($state, $cursor, 1));
            $plans[$state->value] = $recording->planOfTheLastQuery($this->connection);
        }
        $queue = new DbalPaymentRefundQueue(new BoundedCounter($recording));
        self::assertEquals(new BoundedCount(3, false), $queue->pending());
        $plans['queue'] = $recording->planOfTheLastQuery($this->connection);

        foreach (['pending' => 'payment_payment_refund_pending_idx', 'completed' => 'payment_payment_refund_completed_idx', 'queue' => 'payment_payment_refund_pending_idx'] as $key => $index) {
            self::assertStringContainsString($index, $plans[$key], $plans[$key]);
            self::assertStringNotContainsString('Seq Scan', $plans[$key], $plans[$key]);
            self::assertDoesNotMatchRegularExpression('/^\s*(->\s*)?Sort\b/m', $plans[$key], $plans[$key]);
        }
    }

    public function testThePaymentsOfAnOrderAreListedNewestFirstWithTheirRefunds(): void
    {
        $failed = $this->payment($this->order, status: 'failed', createdAt: '2026-11-05 12:00:00+00:00');
        $refunded = $this->payment($this->order, createdAt: '2026-11-05 12:05:00+00:00', refund: ['order_cancelled', '2026-11-05 13:00:00+00:00'], completion: ['2026-11-06 09:00:00+00:00', 'anna', 'Przelew']);
        $this->payment(Uuid::v7()->toRfc4122());

        $payments = $this->ask(new ListOrderPayments($this->order));

        self::assertEquals([
            new OrderPaymentView($refunded, 'demo-transfer', 'succeeded', 1_230, 'PLN', new \DateTimeImmutable('2026-11-05 12:05:00+00:00'), new \DateTimeImmutable('2026-11-05 12:15:00+00:00'), new RefundView('order_cancelled', new \DateTimeImmutable('2026-11-05 13:00:00+00:00'), new RefundCompletionView(new \DateTimeImmutable('2026-11-06 09:00:00+00:00'), 'anna', 'Przelew'))),
            new OrderPaymentView($failed, 'demo-transfer', 'failed', 1_230, 'PLN', new \DateTimeImmutable('2026-11-05 12:00:00+00:00'), null, null),
        ], $payments);
        self::assertSame([], $this->ask(new ListOrderPayments(Uuid::v7()->toRfc4122())));
        self::assertSame([], $this->ask(new ListOrderPayments('not-a-uuid')));
        $payments = $this->ask(new ListOrderPayments(strtoupper($this->order)));
        self::assertIsArray($payments);
        self::assertCount(2, $payments);
    }

    /**
     * @param array{string, string}|null              $refund
     * @param array{string, string, string|null}|null $completion
     */
    private function payment(string $orderId, string $status = 'succeeded', string $createdAt = '2026-11-05 12:00:00+00:00', ?array $refund = null, ?array $completion = null): string
    {
        return StoredPaymentFixture::payment($this->connection, $orderId, $status, $createdAt, $refund, $completion);
    }

    /**
     * @return list<string>
     */
    private static function ids(PaymentRefundPage $page): array
    {
        return array_map(static fn (PaymentRefundView $view): string => $view->paymentId, $page->items);
    }

    private function list(ListPaymentRefunds $query): PaymentRefundPage
    {
        $page = $this->ask($query);
        self::assertInstanceOf(PaymentRefundPage::class, $page);

        return $page;
    }

    private function ask(object $query): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch($query)->last(HandledStamp::class)?->getResult();
    }

    private function orderNumbers(): QueryBusOrderNumbers
    {
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);

        return new QueryBusOrderNumbers($bus);
    }
}
