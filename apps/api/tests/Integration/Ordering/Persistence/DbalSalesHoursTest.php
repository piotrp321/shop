<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Port\SalesTotals;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalSalesHours;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The sales read models on PostgreSQL, in the transaction DAMA rolls back after each test: a payment goes to the hour
 * of the payment (UTC) and the shard of the order id, and to the products of its day of the Polish calendar; a refund
 * goes to the hour of its completion, without the delivery (docs/features/sales-reports/spec.md). The orders are
 * of the fixture: one line of 1 piece, 10,00 zł net and 12,30 zł gross. The hours are far in the future, so no other
 * row of shop_test is in them.
 */
final class DbalSalesHoursTest extends KernelTestCase
{
    private Connection $connection;
    private DbalSalesHours $sales;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->sales = new DbalSalesHours($connection);
        $this->connection->executeStatement('DELETE FROM ordering_sales_hour');
        $this->connection->executeStatement('DELETE FROM ordering_sales_product_day');
    }

    public function testAPaymentGoesToItsHourAndShardWithTheGoodsWithoutTheDelivery(): void
    {
        $this->pay('a1', '2031-05-04 12:59:59+00:00', deliveryGross: 1_230);
        $this->pay('b1', '2031-05-04 12:00:00+00:00');
        $this->pay('0f', '2031-05-04 13:00:00+00:00');

        self::assertSame([
            ['hour_start' => '2031-05-04 12:00:00+00', 'shard' => 1, 'order_count' => 2, 'quantity' => 2, 'net' => 2_000, 'gross' => 2_460, 'refund_net' => 0, 'refund_gross' => 0],
            ['hour_start' => '2031-05-04 13:00:00+00', 'shard' => 15, 'order_count' => 1, 'quantity' => 1, 'net' => 1_000, 'gross' => 1_230, 'refund_net' => 0, 'refund_gross' => 0],
        ], $this->hours());
    }

    public function testAPaymentGoesToTheProductsOfItsPolishDay(): void
    {
        // 23:30 UTC on 4 May is 01:30 on 5 May in Warsaw.
        $late = $this->pay('01', '2031-05-04 23:30:00+00:00');
        $early = $this->pay('02', '2031-05-04 21:59:59+00:00');
        // The same product paid again that day: one row with both.
        $again = $this->pay('03', '2031-05-05 08:00:00+00:00', productId: $this->productOf($late));

        self::assertSame([
            ['day' => '2031-05-04', 'product_id' => $this->productOf($early), 'quantity' => 1, 'net' => 1_000, 'gross' => 1_230],
            ['day' => '2031-05-05', 'product_id' => $this->productOf($again), 'quantity' => 2, 'net' => 2_000, 'gross' => 2_460],
        ], $this->productDays());
    }

    public function testAnUnpaidOrderAddsNothing(): void
    {
        $this->sales->add(OrderId::fromString(OrderingFixture::order($this->connection)));

        self::assertSame([], $this->hours());
        self::assertSame([], $this->productDays());
    }

    public function testTheRefundOfACancellationGoesToTheHourOfItsCompletionWithoutTheDelivery(): void
    {
        $whole = $this->pay('01', '2031-05-04 10:00:00+00:00', deliveryGross: 1_230);
        $this->cancel($whole, 2_460, '2031-05-06 09:15:00+00:00');
        $part = $this->pay('11', '2031-05-04 10:00:00+00:00');
        // Half of 12,30 zł: the net in the proportion of the goods, 5,00 zł (500,5 down: half up of 615 × 1000 / 1230).
        $this->cancel($part, 615, '2031-05-06 09:45:00+00:00');

        self::assertSame(
            [['hour_start' => '2031-05-06 09:00:00+00', 'shard' => 1, 'order_count' => 0, 'quantity' => 0, 'net' => 0, 'gross' => 0, 'refund_net' => 1_500, 'refund_gross' => 1_845]],
            array_values(array_filter($this->hours(), static fn (array $row): bool => '2031-05-06 09:00:00+00' === $row['hour_start'])),
        );
    }

    public function testTheRefundOfAReturnLeavesOutTheDeliveryOfTheLastReturnOfAReturnedOrder(): void
    {
        $order = $this->pay('01', '2031-05-04 10:00:00+00:00', deliveryGross: 1_230);
        $first = $this->return($order, 1, 615, '2031-05-07 10:00:00+00:00');
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'returned', shipped_at = paid_at, delivered_at = paid_at, returned_at = paid_at WHERE id = ?", [$order]);
        $last = $this->return($order, 2, 615 + 1_230, '2031-05-07 10:30:00+00:00');

        self::assertSame(
            [['hour_start' => '2031-05-07 10:00:00+00', 'shard' => 1, 'order_count' => 0, 'quantity' => 0, 'net' => 0, 'gross' => 0, 'refund_net' => 1_000, 'refund_gross' => 1_230]],
            array_values(array_filter($this->hours(), static fn (array $row): bool => '2031-05-07 10:00:00+00' === $row['hour_start'])),
            'both halves of the goods, without the delivery of the last return',
        );
        self::assertNotSame($first, $last);
    }

    public function testTheTotalsSumTheHoursFromTheStartToTheEndExclusive(): void
    {
        $this->pay('01', '2031-05-04 10:15:00+00:00');
        $this->pay('02', '2031-05-04 11:59:59+00:00');
        $this->pay('03', '2031-05-04 12:00:00+00:00');

        self::assertEquals(new SalesTotals(2, 2_460), $this->sales->totals(self::at('2031-05-04 10:00:00+00:00'), self::at('2031-05-04 12:00:00+00:00')));
        self::assertEquals(new SalesTotals(1, 1_230), $this->sales->totals(self::at('2031-05-04 12:00:00+00:00'), self::at('2031-05-04 13:00:00+00:00')));
        self::assertEquals(new SalesTotals(0, 0), $this->sales->totals(self::at('2031-05-04 13:00:00+00:00'), self::at('2031-05-05 13:00:00+00:00')));
    }

    public function testAnAdditionInATransactionThatRollsBackLeavesNothing(): void
    {
        $this->pay('01', '2031-05-04 10:15:00+00:00');

        $this->connection->beginTransaction();
        $this->pay('11', '2031-05-04 10:20:00+00:00');
        $this->connection->rollBack();

        self::assertEquals(new SalesTotals(1, 1_230), $this->sales->totals(self::at('2031-05-04 10:00:00+00:00'), self::at('2031-05-04 11:00:00+00:00')));
        self::assertCount(1, $this->productDays());
    }

    /**
     * A paid order whose id ends with the byte $lastByte (hexadecimal; its low four bits are the shard), added to the
     * sales.
     */
    private function pay(string $lastByte, string $paidAt, int $deliveryGross = 0, ?string $productId = null): string
    {
        $id = OrderingFixture::order($this->connection, paid: true, paidAt: $paidAt, id: '0192f0c4-7c1a-7c4e-9a6e-'.bin2hex(random_bytes(5)).$lastByte, deliveryGross: $deliveryGross);
        if (null !== $productId) {
            $this->connection->executeStatement('UPDATE ordering_order_line SET product_id = ? WHERE order_id = ?', [$productId, $id]);
        }
        $this->sales->add(OrderId::fromString($id));

        return $id;
    }

    private function cancel(string $orderId, int $refund, string $completedAt): void
    {
        $this->connection->executeStatement(
            "UPDATE ordering_order SET status = 'cancelled', cancelled_at = paid_at, cancellation_reason = 'staff', refund_amount = ?, refund_due_at = paid_at, refund_completed_at = ?, refund_completed_by_staff_id = 'kc-staff', refund_completed_by_username = 'anna' WHERE id = ?",
            [$refund, $completedAt, $orderId],
        );
        $this->sales->addRefund(OrderId::fromString($orderId), null);
    }

    private function return(string $orderId, int $sequence, int $refund, string $completedAt): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            "INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, refund_completed_at, refund_completed_by_staff_id, refund_completed_by_username)
             VALUES (?, ?, ?, ?, 'kc-staff', 'anna', 'Zwrot', '[{\"variantId\": \"x\", \"quantity\": 1}]', ?, ?, ?, 'kc-staff', 'anna')",
            [$id, $orderId, $sequence, $completedAt, $refund, $completedAt, $completedAt],
        );
        $this->sales->addRefund(OrderId::fromString($orderId), OrderReturnId::fromString($id));

        return $id;
    }

    private function productOf(string $orderId): string
    {
        $id = $this->connection->fetchOne('SELECT CAST(product_id AS text) FROM ordering_order_line WHERE order_id = ?', [$orderId]);
        \assert(\is_string($id));

        return $id;
    }

    private static function at(string $moment): \DateTimeImmutable
    {
        return new \DateTimeImmutable($moment);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function hours(): array
    {
        return $this->connection->fetchAllAssociative("SELECT to_char(hour_start AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') || '+00' AS hour_start, shard, order_count, quantity, net, gross, refund_net, refund_gross FROM ordering_sales_hour ORDER BY hour_start, shard");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productDays(): array
    {
        return $this->connection->fetchAllAssociative('SELECT CAST(day AS text) AS day, CAST(product_id AS text) AS product_id, quantity, net, gross FROM ordering_sales_product_day ORDER BY day, product_id');
    }
}
