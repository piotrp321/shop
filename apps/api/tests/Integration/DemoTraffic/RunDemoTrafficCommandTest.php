<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Uid\Uuid;

/**
 * The anchor of the demo data that the CronJob passes (docs/features/demo-traffic/spec.md, W1) in both forms of the
 * anchor of the generator, a date and a UTC moment; any other value fails the run before it does anything. The buyers
 * want what sold before the anchor, whatever the gap after it, and a sold out variant they want gets a delivery (W2, W5).
 */
final class RunDemoTrafficCommandTest extends KernelTestCase
{
    public function testTheAnchorIsADateOrAUtcMomentAndAnythingElseFailsTheRun(): void
    {
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        foreach (['2026-11-19', '2026-11-19T00:00:00Z', '2026-11-19T00:00:00+00:00'] as $anchor) {
            self::assertSame(0, $tester->run(['command' => 'demo-traffic:run', '--anchor' => $anchor]), $anchor);
            self::assertStringContainsString('Expected ', $tester->getDisplay(), $anchor);
        }
        foreach (['19.11.2026', '2026-11-19 00:00', ''] as $anchor) {
            self::assertNotSame(0, $tester->run(['command' => 'demo-traffic:run', '--anchor' => $anchor]), $anchor);
            self::assertStringContainsString('--anchor must be', $tester->getDisplay(), $anchor);
        }
    }

    public function testASoldOutBestsellerOfTheHistoryGetsADeliveryAlthoughItsOrdersAreRefused(): void
    {
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $connection = $entityManager->getConnection();
        $anchor = new \DateTimeImmutable('-40 days');
        [$bestseller] = OrderingFixture::variant($connection, 1000, 0);
        $sold = OrderingFixture::order($connection, 'anna@example.org', placedAt: $anchor->modify('-1 hour')->format(\DATE_ATOM));
        $connection->executeStatement('UPDATE ordering_order_line SET variant_id = ? WHERE order_id = ?', [$bestseller, $sold]);
        // The first order after a gap of 39 days, of a variant without stock: no moment before the anchor leads to it.
        $afterTheGap = OrderingFixture::order($connection, 'ewa@example.org', paid: true, placedAt: '-1 day');
        $connection->executeStatement("UPDATE ordering_order SET status = 'delivered', shipped_at = now(), delivered_at = now() WHERE id = ?", [$afterTheGap]);
        $connection->executeStatement('UPDATE ordering_order SET demo = true WHERE id IN (?, ?)', [$sold, $afterTheGap]);
        // The generated staff member who takes the delivery.
        $connection->executeStatement(
            "INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type, staff_id, staff_username) VALUES (?, 10, 'shipped', 'delivered', now(), 'staff', ?, 'demo.admin.1')",
            [$afterTheGap, Uuid::v5(Uuid::v4(), 'demo')->toRfc4122()],
        );
        $tester = new ApplicationTester($application);

        $tester->run(['command' => 'demo-traffic:run', '--anchor' => $anchor->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), '--orders' => '30']);

        self::assertMatchesRegularExpression('/^order +done 0, refused 30, failed 0$/m', $tester->getDisplay());
        self::assertMatchesRegularExpression('/^  refused \d+: ProductNotPurchasable$/m', $tester->getDisplay());
        self::assertGreaterThanOrEqual(20, OrderingFixture::stock($connection, $bestseller)[0]);
    }
}
