<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\DemoTraffic\Schedule;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalDemoOrderFlag;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The simulator works only on the demo data (docs/features/demo-traffic/spec.md, W7, D3) on shop_test, rolled back after
 * each test: a step is due for a demo order only, never for an order of a real visitor in the same state, and the flag
 * marks only the order the simulator placed and its own requests.
 */
final class ScheduleTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
    }

    public function testAStepIsDueOnlyForADemoOrder(): void
    {
        $now = new \DateTimeImmutable();
        $paidAt = $now->modify('-4 days')->format(\DATE_ATOM);
        $placedAt = $now->modify('-5 days')->format(\DATE_ATOM);
        $demoPaid = OrderingFixture::order($this->connection, paid: true, paidAt: $paidAt, placedAt: $placedAt);
        $realPaid = OrderingFixture::order($this->connection, paid: true, paidAt: $paidAt, placedAt: $placedAt);
        $demoShipped = OrderingFixture::order($this->connection, paid: true, paidAt: $paidAt, placedAt: $placedAt);
        $realShipped = OrderingFixture::order($this->connection, paid: true, paidAt: $paidAt, placedAt: $placedAt);
        $this->connection->executeStatement(
            "UPDATE ordering_order SET status = 'shipped', shipped_at = ? WHERE id IN (?, ?)",
            [$now->modify('-5 days')->format(\DATE_ATOM), $demoShipped, $realShipped],
        );
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id IN (?, ?)', [$demoPaid, $demoShipped]);
        $schedule = new Schedule($this->connection);
        $ours = [$demoPaid, $realPaid, $demoShipped, $realShipped];
        $ids = static fn (array $rows): array => array_values(array_filter(array_column($rows, 'id'), static fn (mixed $id): bool => \in_array($id, $ours, true)));

        self::assertSame([$demoPaid], $ids($schedule->shipments($now, 1000)), 'paid more than 3 days ago: shipped, or cancelled');
        self::assertSame([$demoShipped], $ids($schedule->deliveries($now, 1000)), 'shipped more than 4 days ago: delivered');
    }

    public function testTheFlagMarksOnlyTheOrderOfTheSimulatorAndItsRequests(): void
    {
        $simulated = OrderingFixture::order($this->connection, paid: true);
        $real = OrderingFixture::order($this->connection, paid: true);
        // A visitor signed in as the demo customer asked first; the simulator's request is the second of the order.
        $visitorRequest = $this->request($simulated, 1);
        $simulatedRequest = $this->request($simulated, 2);
        $realRequest = $this->request($real, 1);
        $flag = new DbalDemoOrderFlag($this->connection);

        $flag->mark($simulated);
        $flag->markReturnRequest($simulatedRequest);
        $flag->mark($simulated);

        self::assertSame([$simulated], $this->connection->fetchFirstColumn('SELECT id FROM ordering_order WHERE demo AND id IN (?, ?)', [$simulated, $real]));
        self::assertSame([$simulatedRequest], $this->connection->fetchFirstColumn('SELECT id FROM ordering_return_request WHERE demo AND id IN (?, ?, ?)', [$visitorRequest, $simulatedRequest, $realRequest]));
    }

    private function request(string $orderId, int $sequence): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            "INSERT INTO ordering_return_request (id, order_id, sequence, kind, description, lines, submitted_at, idempotency_key, request_fingerprint, status, version)
             VALUES (?, ?, ?, 'withdrawal', NULL, ?, now(), ?, ?, 'submitted', 1)",
            [$id, $orderId, $sequence, '[{"variantId": "'.Uuid::v7()->toRfc4122().'", "quantity": 1}]', 'key-'.$id, str_repeat('a', 64)],
        );

        return $id;
    }
}
