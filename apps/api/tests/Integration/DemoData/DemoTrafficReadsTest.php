<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoTraffic\Market;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reads of the demo traffic on the data of the real generator (profile small, docs/features/demo-traffic/spec.md,
 * W1, W2, W4), on shop_test in the transaction of the test: the rate of the orders counts the generated orders of the
 * weeks before the anchor, and the generated data has the buyers and the staff members the simulator acts as. A read
 * whose filter misses the ids, keys or addresses the generator writes would leave the simulator without traffic.
 */
final class DemoTrafficReadsTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    protected function setUp(): void
    {
        self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM ordering_order')), 'shop_test has orders that are not the ones of this test.');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        gc_collect_cycles();
        gc_mem_caches();
    }

    #[\PHPUnit\Framework\Attributes\Group('demo-data-smoke')]
    public function testTheSimulatorFindsItsRateBuyersAndStaffInTheGeneratedData(): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:order-numbers');
        $this->succeeds('demo-data:orders');
        $connection = $this->connection();
        $anchor = new \DateTimeImmutable(self::ANCHOR);
        $now = $anchor->modify('+2 days');
        $market = new Market($connection);

        // Windows of a whole week, so that the small profile has orders in each: the four weeks before the anchor.
        $generated = $this->int($connection->fetchOne(
            'SELECT count(*) FROM ordering_order WHERE demo AND placed_at > ? AND placed_at <= ?',
            [$now->modify('-5 weeks')->format(\DATE_ATOM), $now->modify('-1 week')->format(\DATE_ATOM)],
        ));
        self::assertGreaterThan(0, $generated);
        self::assertEqualsWithDelta($generated / 4, $market->expectedOrders($now, 604800, $anchor), 0.0001);

        self::assertNotNull($market->returningBuyer(true, $now), 'a generated customer comes back');
        self::assertNotNull($market->returningBuyer(false, $now), 'a guest comes back');
        self::assertNotSame([], $market->staff(), 'the generated staff handled the latest delivered orders');
    }
}
