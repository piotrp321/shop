<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\DemoTraffic\Market;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The reads of the simulator take only what the generator made (docs/features/demo-traffic/spec.md, W1, W2, W4): the
 * rate of the orders from the generated history before the anchor, never from the simulator's own orders; a buyer only from a demo order
 * with a reserved address that nobody edited; only generated staff members. A sample the demo data lacks is no text, never an empty one, and the texts the domain requires are still there (W4):
 * a complaint without a description and a rejection without a reason are refused, and would be refused for ever.
 */
final class MarketTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('DELETE FROM ordering_return_request WHERE demo');
    }

    public function testWithoutASampleOnlyTheRequiredTextsAreGiven(): void
    {
        $market = new Market($this->connection);
        $now = new \DateTimeImmutable();

        self::assertNull($market->requestDescription('changed_mind', $now), 'a withdrawal needs no description');
        self::assertGreaterThanOrEqual(10, mb_strlen((string) $market->requestDescription('damaged', $now)), 'a complaint needs one');
        self::assertNotSame('', trim($market->rejectionReason('withdrawal', $now)));
        self::assertNotSame('', trim($market->rejectionReason('complaint', $now)));
    }

    public function testTheRateComesFromTheGeneratedOrdersOfTheWeeksBeforeTheAnchor(): void
    {
        $now = new \DateTimeImmutable('2027-03-10 12:00:00+00:00');
        $at = static fn (int $weeks): string => $now->modify("-{$weeks} weeks")->modify('-60 seconds')->format(\DATE_ATOM);
        // The anchor is 10 weeks and a day back: the windows are those of the weeks 11 to 14 back.
        $anchor = $now->modify('-10 weeks')->modify('-1 day');
        foreach ([10, 11, 11, 12, 13, 14, 15] as $weeks) {
            $this->demo(OrderingFixture::order($this->connection, placedAt: $at($weeks)));
        }
        // The orders of the simulator (the prefix of their key), after the anchor and in a counted window, never count.
        foreach ([1, 1, 1, 2, 3, 4, 11] as $weeks) {
            $simulated = $this->demo(OrderingFixture::order($this->connection, placedAt: $at($weeks)));
            $this->connection->executeStatement('UPDATE ordering_order SET idempotency_key = ? WHERE id = ?', [Market::ORDER_KEY_PREFIX.Uuid::v4()->toRfc4122(), $simulated]);
        }

        self::assertEqualsWithDelta(5 / 4, new Market($this->connection)->expectedOrders($now, 300, $anchor), 0.0001);
    }

    public function testTheBuyerIsNeverAnOrderWithAnotherAddressOrEditedInThePanel(): void
    {
        $placed = new \DateTimeImmutable('-1 minute')->format(\DATE_ATOM);
        $this->demo(OrderingFixture::order($this->connection, email: 'jan.kowalski@gmail.com', placedAt: $placed));
        $edited = $this->demo(OrderingFixture::order($this->connection, email: 'ewa@example.net', placedAt: $placed));
        $this->connection->executeStatement(
            "INSERT INTO ordering_order_details_change (order_id, position, occurred_at, staff_id, staff_username, changes) VALUES (?, 1, now(), 'staff', 'admin', '{}')",
            [$edited],
        );
        $generated = $this->demo(OrderingFixture::order($this->connection, email: 'Anna.Nowak.7@Example.ORG', placedAt: $placed));

        self::assertSame($generated, new Market($this->connection)->returningBuyer(false, new \DateTimeImmutable())['id'] ?? null);
    }

    public function testOnlyTheGeneratedStaffActs(): void
    {
        $order = $this->demo(OrderingFixture::order($this->connection, paid: true));
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'delivered', shipped_at = now(), delivered_at = now() WHERE id = ?", [$order]);
        $generated = self::v5();
        foreach ([[$generated, 'demo.admin.1'], [Uuid::v4()->toRfc4122(), 'piotr']] as $position => [$id, $username]) {
            $this->connection->executeStatement(
                "INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type, staff_id, staff_username) VALUES (?, ?, 'paid', 'shipped', now(), 'staff', ?, ?)",
                [$order, $position + 10, $id, $username],
            );
        }

        self::assertSame([['staff_id' => $generated, 'staff_username' => 'demo.admin.1']], new Market($this->connection)->staff());
    }

    private function demo(string $orderId): string
    {
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id = ?', [$orderId]);

        return $orderId;
    }

    /**
     * An id of the generator (DemoUuid: UUID version 5).
     */
    private static function v5(): string
    {
        return Uuid::v5(Uuid::v4(), 'demo')->toRfc4122();
    }
}
