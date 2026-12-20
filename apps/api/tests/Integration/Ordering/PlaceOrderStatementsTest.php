<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering;

use App\Inventory\Application\Query\GetPickingPlan;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The statements of a placement and of the picking plan of its order do not grow with the number of lines: the cart
 * is read under its lock with its lines in one query and emptied with one DELETE, the stocks are locked, written and
 * given their movements together (docs/features/checkout/spec.md). The rows of the order lines are the only writes
 * of one row per line: one statement prepared once and executed for each line.
 */
final class PlaceOrderStatementsTest extends MessagingKernelTestCase
{
    private Connection $db;
    private StatementCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->connection();
        OrderingFixture::freeDeliveryMethod($this->db);
        $counter = self::getContainer()->get(StatementCounter::class);
        \assert($counter instanceof StatementCounter);
        $this->counter = $counter;
    }

    public function testAPlacementOfTenLinesAndItsPickingPlanTakeAsManyStatementsAsOfOneLine(): void
    {
        // The first placement of the process warms what is read once per process.
        $this->place($this->command(1));

        $placements = [];
        $plans = [];
        foreach ([1, 10] as $lines) {
            $command = $this->command($lines);
            $order = null;
            $placements[$lines] = $this->measure(function () use ($command, &$order): void {
                $order = $this->place($command);
            });
            \assert($order instanceof PlacedOrder);
            $orderId = $order->order->orderId;
            $plans[$lines] = $this->measure(fn () => $this->bus('query.bus')->dispatch(new GetPickingPlan($orderId)));
        }

        self::assertSame($placements[1][0], $placements[10][0], 'the same statements for one line and for ten');
        self::assertSame($placements[1][1] + 9, $placements[10][1], 'one more execution per line: the INSERT of the order line');
        self::assertSame($plans[1], $plans[10]);
    }

    private function command(int $lines): PlaceOrder
    {
        $cartLines = [];
        for ($i = 0; $i < $lines; ++$i) {
            // A stock far from the thresholds of the levels of availability, so no StockLevelChanged goes to the outbox.
            [$variant] = OrderingFixture::variant($this->db, 1_000, 100);
            $cartLines[] = [$variant, 1];
        }
        $cart = CartFixture::cart($this->db, expiresAt: '+3 days', lines: $cartLines);

        return new PlaceOrder(
            CartReference::guest($cart), 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa',
            OrderingFixture::FREE_DELIVERY_METHOD, $lines * 1_230, OrderingFixture::expected($cartLines), 'key-'.$cart,
        );
    }

    private function place(PlaceOrder $command): PlacedOrder
    {
        $placed = $this->bus('command.bus')->dispatch($command)->last(HandledStamp::class)?->getResult();
        \assert($placed instanceof PlacedOrder);

        return $placed;
    }

    /**
     * @return array{int, int} the statements prepared or run and their executions
     */
    private function measure(callable $run): array
    {
        [$statements, $executions] = [$this->counter->count(), $this->counter->executions()];
        $run();

        return [$this->counter->count() - $statements, $this->counter->executions() - $executions];
    }

    private function bus(string $name): MessageBusInterface
    {
        $bus = self::getContainer()->get($name);
        \assert($bus instanceof MessageBusInterface);

        return $bus;
    }
}
