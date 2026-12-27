<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\DemoTraffic\Desk;
use App\DemoTraffic\Schedule;
use App\DemoTraffic\Tally;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalDemoOrderFlag;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The simulator works only on the demo data (docs/features/demo-traffic/spec.md, W7, D3) on shop_test, rolled back after
 * each test: a step is due for a demo order only, never for an order of a real visitor in the same state, and the flag
 * marks only the order the simulator placed and its own requests. No step acts on a demo order someone changed: one
 * with another address than the reserved ones or edited in the panel (its data may be real, W4). A cancellation by the
 * staff carries the note it requires.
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

    public function testNoStepActsOnADemoOrderWithAnotherAddressOrEditedInThePanel(): void
    {
        $now = new \DateTimeImmutable();
        $paid = fn (string $email): string => OrderingFixture::order($this->connection, $email, true, $now->modify('-4 days')->format(\DATE_ATOM), placedAt: $now->modify('-5 days')->format(\DATE_ATOM));
        $generated = $paid('anna@example.org');
        $readdressed = $paid('anna@gmail.com');
        $edited = $paid('ewa@example.net');
        $this->connection->executeStatement(
            "INSERT INTO ordering_order_details_change (order_id, position, occurred_at, staff_id, staff_username, changes) VALUES (?, 1, now(), 'staff', 'admin', '{}')",
            [$edited],
        );
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id IN (?, ?, ?)', [$generated, $readdressed, $edited]);
        $ours = [$generated, $readdressed, $edited];

        self::assertSame([$generated], array_values(array_filter(
            array_column(new Schedule($this->connection)->shipments($now, 1000), 'id'),
            static fn (mixed $id): bool => \in_array($id, $ours, true),
        )));
    }

    public function testTheStaffCancelsAPaidOrderWithANote(): void
    {
        $now = new \DateTimeImmutable();
        // An order whose share of the cancellation by the staff falls in its 2 %: the step cancels instead of shipping.
        do {
            $id = Uuid::v7()->toRfc4122();
        } while (hexdec(substr(md5($id.':staff-cancel'), 0, 8)) / 4294967296 >= 0.02);
        $order = OrderingFixture::order($this->connection, id: $id, paid: true, paidAt: $now->modify('-4 days')->format(\DATE_ATOM), placedAt: $now->modify('-5 days')->format(\DATE_ATOM));
        // The reservation of the order (keyed by its id), which the cancellation releases.
        $this->connection->executeStatement("INSERT INTO inventory_reservation (reservation_key, status, created_at, updated_at) VALUES (?, 'active', now(), now())", [$order]);
        // The generated staff member the step acts as: one who handled a delivered demo order.
        $delivered = OrderingFixture::order($this->connection, paid: true);
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'delivered', shipped_at = now(), delivered_at = now() WHERE id = ?", [$delivered]);
        $this->connection->executeStatement(
            "INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type, staff_id, staff_username) VALUES (?, 10, 'shipped', 'delivered', now(), 'staff', ?, 'demo.admin.1')",
            [$delivered, Uuid::v5(Uuid::v4(), 'demo')->toRfc4122()],
        );
        $this->connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id IN (?, ?)', [$order, $delivered]);
        $desk = self::getContainer()->get(Desk::class);
        self::assertInstanceOf(Desk::class, $desk);

        $desk->run($now, $now, 1000, $tally = new Tally());

        self::assertSame(['done' => 1, 'refused' => 0, 'failed' => 0], $tally->counts()['cancel'] ?? null);
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$order]));
        self::assertNotEmpty($this->connection->fetchOne("SELECT note FROM ordering_order_status_change WHERE order_id = ? AND to_status = 'cancelled'", [$order]));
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
