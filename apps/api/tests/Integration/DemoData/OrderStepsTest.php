<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Orders\OrderGenerator;
use App\DemoData\Profile\DemoProfile;
use App\DemoData\Profile\RunContext;
use App\Inventory\Domain\Reservation\ReservationKey;
use App\Inventory\Domain\Stock\VariantId as StockVariantId;
use App\Inventory\Infrastructure\Persistence\Doctrine\DoctrineReservationRepository;
use App\Inventory\Infrastructure\Persistence\Doctrine\DoctrineStockItemRepository;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\Infrastructure\Persistence\Doctrine\DoctrineOrderRepository;
use App\Ordering\Infrastructure\Persistence\Doctrine\DoctrineReturnRequestRepository;
use App\Payment\Domain\OrderId as PaymentOrderId;
use App\Payment\Domain\ProviderCode;
use App\Payment\Domain\RequestFingerprint as PaymentFingerprint;
use App\Payment\Infrastructure\Persistence\Doctrine\DoctrinePaymentRepository;
use App\Pricing\Domain\DiscountCode\OrderId as PricingOrderId;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeUsageRepository;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The order steps of the generator with the profile small (orders, stock, the number sequence), on shop_test in the
 * transaction of the test, after the steps of the catalog and the prices: the rows are the ones the generator computes,
 * read back through the repositories of Ordering, Payment, Pricing and Inventory, and the stock keeps its invariants.
 */
final class OrderStepsTest extends KernelTestCase
{
    use RunsDemoDataSteps;

    private const string NAMESPACE = '8d3b6f1e-5a27-4c90-b1e4-7f02a96c35d8';
    private const int ORDERS = 5_000;

    protected function setUp(): void
    {
        foreach (['catalog_product', 'ordering_order', 'payment_payment', 'inventory_stock_item', 'inventory_reservation', 'inventory_stock_movement', 'pricing_discount_code_usage'] as $table) {
            self::assertSame(0, $this->int($this->connection()->fetchOne('SELECT count(*) FROM '.$table)), 'shop_test has rows in '.$table.' that are not the ones of this test.');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // The generated catalog of a test is large: give its chunks back, since the suite runs in one process.
        gc_collect_cycles();
        gc_mem_caches();
    }

    private static function context(): RunContext
    {
        return new RunContext(new DemoProfile('small', 20, 1_000, 2_000, self::ORDERS, 5), self::NAMESPACE, 500, new \DateTimeImmutable(self::ANCHOR));
    }

    #[\PHPUnit\Framework\Attributes\Group('demo-data-smoke')]
    public function testTheStepsEndWithCodeZeroFillTheTablesAndPublishNothing(): void
    {
        $messages = $this->int($this->connection()->fetchOne('SELECT count(*) FROM messenger_messages'));
        $this->generatedSteps();

        $this->orderSteps();

        $connection = $this->connection();
        self::assertSame(self::ORDERS, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order')));
        self::assertSame(self::ORDERS, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE demo')), 'every generated order is demo, out of the retention of personal data');
        self::assertGreaterThan(self::ORDERS, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_line')));
        self::assertGreaterThan(2 * self::ORDERS, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_status_change')));
        // A paid order has its payment; the payments to give back (a second one, one after the deadline) come besides it.
        self::assertSame($this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE paid_at IS NOT NULL')), $this->int($connection->fetchOne('SELECT count(*) FROM payment_payment WHERE refund_required_reason IS NULL')));
        self::assertGreaterThan(0, $this->int($connection->fetchOne('SELECT count(*) FROM payment_payment WHERE refund_required_reason IS NOT NULL')));
        self::assertSame($this->int($connection->fetchOne('SELECT count(*) FROM ordering_order WHERE discount_code IS NOT NULL')), $this->int($connection->fetchOne('SELECT count(*) FROM pricing_discount_code_usage')));
        self::assertSame($this->int($connection->fetchOne('SELECT count(*) FROM catalog_product_variant')), $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_item WHERE product_id IS NOT NULL')));
        // No event, no scheduled message, no e-mail of an order.
        self::assertSame($messages, $this->int($connection->fetchOne('SELECT count(*) FROM messenger_messages')));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name IN ('outbox', 'scheduled')")));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM ordering_order_notification')));
    }

    public function testTheRowsAreTheOnesTheGeneratorComputesFromTheSeed(): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:orders');

        $generator = OrderGenerator::forRun(new Dictionaries(self::directory()), new PersonDictionaries(self::directory()), self::context());
        $expected = $generator->part(7);
        self::assertCount(500, $expected);
        foreach ($expected as $order) {
            $row = $this->connection()->fetchAssociative('SELECT * FROM ordering_order WHERE id = ?', [$order->id]);
            self::assertIsArray($row, $order->number);
            self::assertSame([$order->number, $order->status, $order->ownerType, $order->customerId, $order->email, $order->totalGross, $order->requestFingerprint, $order->discountCode], [$row['number'], $row['status'], $row['owner_type'], $row['customer_id'], $row['email'], $this->int($row['total_gross']), $row['request_fingerprint'], $row['discount_code']]);
            self::assertSame($order->placedAt->getTimestamp(), new \DateTimeImmutable($this->text($row['placed_at']))->getTimestamp());
            $lines = $this->connection()->fetchAllAssociative('SELECT id, variant_id, unit_gross, line_gross, discount_gross, promotion_id FROM ordering_order_line WHERE order_id = ? ORDER BY position', [$order->id]);
            self::assertSame(
                array_map(static fn ($line): array => [$line->id, $line->variantId, $line->unitGross, $line->lineGross, $line->discountGross, $line->promotionId], $order->lines),
                array_map(fn (array $line): array => [$line['id'], $line['variant_id'], $this->int($line['unit_gross']), $this->int($line['line_gross']), $this->int($line['discount_gross']), $line['promotion_id']], $lines),
            );
            self::assertSame(\count($order->history), $this->int($this->connection()->fetchOne('SELECT count(*) FROM ordering_order_status_change WHERE order_id = ?', [$order->id])));
        }
    }

    public function testTwoRunsGiveTheSameRowsButOtherTokensAndKeys(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $first = $this->orderChecksums();
        $secrets = $this->secrets();

        $this->connection()->executeStatement('TRUNCATE ordering_unpaid_order_claim, ordering_order_notification, ordering_return_request_notification, ordering_order_return_notification, ordering_order_access_link_notification, ordering_return_request, ordering_order_return, ordering_order_note, ordering_order_status_change, ordering_order_details_change, ordering_order_line, ordering_order_delivery_vat, ordering_order, payment_payment, pricing_discount_code_usage, inventory_stock_transfer_line, inventory_stock_transfer, inventory_reservation_line, inventory_reservation, inventory_stock_movement, inventory_warehouse_stock, inventory_stock_item, invoicing_invoice_notification, invoicing_invoice, review_product_review, review_product_rating RESTART IDENTITY');
        $this->orderSteps();

        self::assertSame($first, $this->orderChecksums());
        $again = $this->secrets();
        self::assertCount(\count($secrets), $again);
        self::assertSame([], array_intersect($secrets, $again), 'No guest token or idempotency key repeats.');
    }

    public function testAPlacementRebuiltFromTheSeedFindsNoOrder(): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:orders');
        $orders = new DoctrineOrderRepository($this->entityManager());

        // Every value a request could compute from the public seed: the ids, numbers and names of the orders.
        foreach ($this->connection()->fetchAllAssociative('SELECT id, number FROM ordering_order ORDER BY number LIMIT 300') as $index => $row) {
            foreach ([$this->text($row['id']), $this->text($row['number']), DemoUuid::v5(self::NAMESPACE, 'order:'.$index), DemoUuid::v5(self::NAMESPACE, 'idempotency:'.$index)] as $candidate) {
                self::assertNull($orders->findByIdempotencyKey(IdempotencyKey::fromString($candidate)), $candidate);
            }
        }
        // The keys and the guest tokens are random: a UUID v4 and 32 random bytes.
        self::assertSame(0, $this->int($this->connection()->fetchOne("SELECT count(*) FROM ordering_order WHERE idempotency_key !~ '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'")));
        self::assertSame(0, $this->int($this->connection()->fetchOne("SELECT count(*) FROM ordering_order WHERE owner_type = 'guest' AND length(access_token) <> 43")));
    }

    public function testEveryOrderPaymentStockAndUsageReconstitutesThroughTheRepositories(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();
        $orders = new DoctrineOrderRepository($this->entityManager());
        $payments = new DoctrinePaymentRepository($this->entityManager());
        $usages = new DoctrineDiscountCodeUsageRepository($this->entityManager());
        $reservations = new DoctrineReservationRepository($connection);
        $stock = new DoctrineStockItemRepository($connection, new RecordingDomainEventPublisher());

        foreach ($connection->fetchAllAssociative('SELECT id, paid_at, discount_code, total_gross, payment_state, tracking_number, pickup_point IS NOT NULL AS pickup, delivery_gross FROM ordering_order ORDER BY number') as $position => $row) {
            $id = $this->text($row['id']);
            $order = $orders->get(OrderId::fromString($id));
            self::assertSame($id, $order->id()->toString());
            $this->assertTheDeliveryAndThePaymentStateAreTheOnesOfTheAggregate($order, $row);
            if (null !== $row['paid_at']) {
                $payment = $payments->latestOfOrder(PaymentOrderId::fromString($id));
                self::assertNotNull($payment, $id);
                self::assertSame($this->int($row['total_gross']), $payment->amount()->minorUnits());
                self::assertTrue(PaymentFingerprint::of(PaymentOrderId::fromString($id), $payment->provider())->equals($payment->requestFingerprint()), 'The fingerprint is the one of Payment.');
            }
            if (null !== $row['discount_code']) {
                self::assertNotNull($usages->ofOrder(PricingOrderId::fromString($id)), $id);
            }
            if (0 === $position % 50) {
                $this->entityManager()->clear();
            }
        }

        $keys = array_map($this->text(...), $connection->fetchFirstColumn('SELECT reservation_key FROM inventory_reservation'));
        self::assertNotSame([], $keys);
        foreach ($keys as $key) {
            self::assertNotNull($reservations->find(ReservationKey::fromString($key)), $key);
        }
        $variants = array_map($this->text(...), $connection->fetchFirstColumn('SELECT variant_id FROM inventory_stock_item'));
        $found = 0;
        foreach (array_chunk($variants, 1_000) as $chunk) {
            $found += \count($stock->findMany(array_map(StockVariantId::fromString(...), $chunk)));
        }
        self::assertSame(\count($variants), $found);
        self::assertContains(ProviderCode::DemoCard->value, array_map($this->text(...), $connection->fetchFirstColumn('SELECT DISTINCT provider FROM payment_payment')));
        $this->assertTheRequestsReconstituteWithTheReturnsTheyRegistered();
    }

    /**
     * The aggregate derives from the stored order what the generator wrote: its payment state, the total with the
     * delivery, the delivery with its shares, the pickup point, the tracking number and the SKU of each line.
     *
     * @param array<string, mixed> $row
     */
    private function assertTheDeliveryAndThePaymentStateAreTheOnesOfTheAggregate(Order $order, array $row): void
    {
        $number = $order->number()->toString();
        self::assertSame($this->text($row['payment_state']), $order->paymentState()->value, $number);
        self::assertSame($this->int($row['total_gross']), $order->totals()->gross()->amount(), $number);
        $delivery = $order->delivery();
        self::assertNotNull($delivery, $number);
        self::assertSame($this->int($row['delivery_gross']), $delivery->gross()->amount(), $number);
        self::assertSame((bool) $row['pickup'], null !== $order->pickupPoint(), $number);
        self::assertSame(null === $row['tracking_number'] ? null : $this->text($row['tracking_number']), $order->trackingNumber()?->toString(), $number);
        foreach ($order->lines() as $line) {
            $sku = $this->connection()->fetchOne('SELECT sku FROM catalog_product_variant WHERE id = ?', [$line->variantId()->toString()]);
            self::assertSame($this->text($sku), $line->sku(), $number);
        }
    }

    /**
     * Every generated request reconstitutes through its repository (docs/features/post-sale/spec.md, R9): an accepted
     * one registered the return of its order with its pieces, an open or rejected one is of a delivered order and
     * requests no more than it has.
     */
    private function assertTheRequestsReconstituteWithTheReturnsTheyRegistered(): void
    {
        $this->entityManager()->clear();
        $orders = new DoctrineOrderRepository($this->entityManager());
        $requests = new DoctrineReturnRequestRepository($this->entityManager());
        /** @var array<string, true> $statuses */
        $statuses = [];
        foreach ($this->connection()->fetchFirstColumn('SELECT id FROM ordering_return_request WHERE demo ORDER BY submitted_at, id') as $position => $id) {
            $request = $requests->get(ReturnRequestId::fromString($this->text($id)));
            $order = $orders->get($request->orderId());
            $statuses[$request->status()->value] = true;
            $returnId = $request->returnId();
            if (ReturnRequestStatus::Accepted === $request->status()) {
                self::assertNotNull($returnId, $request->id()->toString());
                $return = $order->returnOf($returnId);
                self::assertNotNull($return, 'the return of an accepted request is one of its order');
                self::assertSame($request->quantities(), $return->quantities());
                self::assertSame($request->id()->toString(), $return->requestId());
            } else {
                self::assertNull($returnId);
                self::assertSame(OrderStatus::Delivered, $order->status(), $request->id()->toString());
                foreach ($request->quantities() as $variant => $pieces) {
                    self::assertGreaterThan(0, $pieces);
                    self::assertLessThanOrEqual($this->orderedPieces($order->id()->toString(), $variant), $pieces);
                }
            }
            if (0 === $position % 50) {
                $this->entityManager()->clear();
            }
        }
        ksort($statuses);
        self::assertSame(['accepted', 'rejected', 'submitted'], array_keys($statuses), 'every status is generated');
    }

    private function orderedPieces(string $orderId, string $variantId): int
    {
        return $this->int($this->connection()->fetchOne('SELECT quantity FROM ordering_order_line WHERE order_id = ? AND variant_id = ?', [$orderId, $variantId]));
    }

    public function testTheAddressBookHoldsEveryAddressTheOrdersOfACustomerWentToTheLastOneTheDefault(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $this->succeeds('demo-data:addresses');

        $connection = $this->connection();
        $shipped = "SELECT DISTINCT customer_id, street, postal_code, city FROM ordering_order WHERE owner_type = 'customer' AND street IS NOT NULL";
        $saved = 'SELECT customer_id, street, postal_code, city FROM customer_address';
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM (($shipped) EXCEPT ($saved)) d")), 'An address of an order is not saved.');
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM (($saved) EXCEPT ($shipped)) d")), 'A saved address no order went to.');
        self::assertSame($this->int($connection->fetchOne('SELECT count(*) FROM customer_address')), $this->int($connection->fetchOne("SELECT count(*) FROM ($saved) s")));
        self::assertGreaterThan(0, $this->int($connection->fetchOne('SELECT count(*) FROM (SELECT customer_id FROM customer_address GROUP BY customer_id HAVING count(*) > 1) m')), 'Some customers have more than one address.');
        // One default per customer: the address of its last order to an address.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM (
                 SELECT DISTINCT ON (customer_id) customer_id, street, postal_code, city FROM ordering_order
                 WHERE owner_type = 'customer' AND street IS NOT NULL ORDER BY customer_id, placed_at DESC, id DESC
             ) l LEFT JOIN customer_address a ON a.customer_id = l.customer_id AND a.is_default
             WHERE (a.street, a.postal_code, a.city) IS DISTINCT FROM (l.street, l.postal_code, l.city)",
        )));

        $before = $this->int($connection->fetchOne('SELECT count(*) FROM customer_address'));
        $this->succeeds('demo-data:addresses');
        self::assertSame($before, $this->int($connection->fetchOne('SELECT count(*) FROM customer_address')), 'A second run adds nothing.');
    }

    public function testTheNumbersGrowWithThePlacementAndTheSequenceIsPastTheLastNumber(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();

        self::assertSame('R-'.OrderNumber::FIRST, $this->text($connection->fetchOne('SELECT number FROM ordering_order ORDER BY placed_at, number LIMIT 1')));
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM (SELECT placed_at, lag(placed_at) OVER (ORDER BY substr(number, 3)::bigint) AS previous FROM ordering_order) t WHERE placed_at < previous',
        )));
        $last = $this->int($connection->fetchOne('SELECT max(substr(number, 3)::bigint) FROM ordering_order'));
        self::assertSame(OrderNumber::FIRST + self::ORDERS - 1, $last);
        self::assertGreaterThan($last, $this->int($connection->fetchOne("SELECT nextval('ordering_order_number_seq')")));
    }

    public function testTheSequenceIsPastTheWholeRangeOfTheGeneratorBeforeAnyOrderIsWritten(): void
    {
        $connection = $this->connection();
        // ALTER SEQUENCE ... RESTART is rolled back with the test, unlike setval.
        $connection->executeStatement('ALTER SEQUENCE ordering_order_number_seq RESTART WITH '.OrderNumber::FIRST);

        $this->succeeds('demo-data:order-numbers');

        // An order of a customer placed now (before, during or after the generation) never gets a number of the generator.
        self::assertGreaterThanOrEqual(OrderNumber::FIRST + self::ORDERS, $this->int($connection->fetchOne("SELECT nextval('ordering_order_number_seq')")));
    }

    public function testTheSequenceNeverGoesBack(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('ALTER SEQUENCE ordering_order_number_seq RESTART WITH 900000');
        // The next number is 900000 and the step may only move it forward (never back to the end of the range of the generator).

        $this->succeeds('demo-data:order-numbers');

        self::assertGreaterThanOrEqual(900_000, $this->int($connection->fetchOne("SELECT nextval('ordering_order_number_seq')")));
    }

    /**
     * @return iterable<string, array{int}> the number of an order that is not of the generator, as the index from the first number
     */
    public static function numbersOutsideTheRange(): iterable
    {
        yield 'past the range' => [self::ORDERS + 7];
        yield 'below the first number' => [-5];
    }

    #[DataProvider('numbersOutsideTheRange')]
    public function testTheStockStepLeavesAnOrderOfACustomerOutsideTheRangeOfTheGeneratorAlone(int $index): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:orders');
        $connection = $this->connection();
        // An order the shop took while the generator ran: a number outside the range, and the reservation the shop made for it.
        $id = $this->text($connection->fetchOne("SELECT id FROM ordering_order WHERE status <> 'paid' AND placed_at > ?::timestamptz - interval '30 days' ORDER BY number LIMIT 1", [self::ANCHOR]));
        $connection->executeStatement('UPDATE ordering_order SET number = ? WHERE id = ?', ['R-'.(OrderNumber::FIRST + $index), $id]);
        $connection->executeStatement("INSERT INTO inventory_reservation (reservation_key, status, created_at, updated_at) VALUES (?, 'active', now(), now())", [$id]);

        $this->succeeds('demo-data:stock');

        self::assertSame('active', $this->text($connection->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$id])));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_reservation_line WHERE reservation_key = ?', [$id])));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE reference = ?', [$id])));
        // The orders of the generator in the window have theirs.
        self::assertGreaterThan(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_reservation WHERE reservation_key <> ?', [$id])));
    }

    public function testTheStockKeepsItsInvariantsAndEndsWithTheLastMovement(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();
        $window = "?::timestamptz - interval '90 days'";

        // Every movement keeps physical >= reserved >= 0, and the last one of a variant is its stock.
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_movement WHERE physical_after < reserved_after OR reserved_after < 0')));
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM inventory_stock_item s JOIN LATERAL (SELECT * FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id ORDER BY m.occurred_at DESC, m.id DESC LIMIT 1) l ON true
             WHERE (l.physical_after, l.reserved_after) IS DISTINCT FROM (s.physical, s.reserved)',
        )));
        // The running sums of the deltas are the values after each movement.
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM (SELECT physical_after, reserved_after, sum(physical_delta) OVER w AS physical, sum(reserved_delta) OVER w AS reserved FROM inventory_stock_movement
             WINDOW w AS (PARTITION BY variant_id ORDER BY occurred_at, id)) t WHERE physical <> physical_after OR reserved <> reserved_after',
        )));
        // Reserved is the sum of the lines of the active reservations, and every paid order has one.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_item s WHERE s.reserved <> coalesce((SELECT sum(l.quantity) FROM inventory_reservation_line l JOIN inventory_reservation r ON r.reservation_key = l.reservation_key WHERE r.status = 'active' AND l.variant_id = s.variant_id), 0)",
        )));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM ordering_order o WHERE o.status = 'paid' AND NOT EXISTS (SELECT 1 FROM inventory_reservation r WHERE r.reservation_key = o.id::text AND r.status = 'active')")));
        self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_reservation WHERE status = 'active'")));
        // Ended reservations and movements only for the orders of the last 90 days, with the keys and sources of the application.
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_reservation r JOIN ordering_order o ON o.id::text = r.reservation_key WHERE o.placed_at < '.$window, [self::ANCHOR])));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_movement WHERE type NOT IN ('receipt', 'transfer_out', 'transfer_in') AND (source <> 'system' OR NOT EXISTS (SELECT 1 FROM inventory_reservation r WHERE r.reservation_key = reference))")));
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_movement m JOIN inventory_warehouse w ON w.id = m.warehouse_id
             WHERE m.type = 'receipt'
               AND (m.source <> 'seed' OR m.reference NOT IN ('opening:' || m.variant_id::text, 'opening:' || m.variant_id::text || ':' || w.code) OR m.occurred_at <> ".$window.')
               -- or the restock of a return by the staff member who restocked it, at the restock
               AND NOT (m.source = \'staff\' AND EXISTS (SELECT 1 FROM ordering_order_return r WHERE m.reference = \'return:\' || r.id::text || \':\' || m.variant_id::text
                                                          AND r.restocked_at = m.occurred_at AND r.restocked_by_staff_id = m.actor_id))',
            [self::ANCHOR],
        )));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_reservation r WHERE NOT EXISTS (SELECT 1 FROM ordering_order o WHERE o.id::text = r.reservation_key AND r.status = CASE WHEN o.status = 'paid' THEN 'active' WHEN o.status = 'cancelled' THEN 'released' ELSE 'committed' END)")));
        // The opening balance is the final stock, what was committed in the window and what is in transit.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_item s
             WHERE coalesce((SELECT sum(o.physical_delta) FROM inventory_stock_movement o WHERE o.variant_id = s.variant_id AND o.type = 'receipt'), 0)
                <> s.physical + coalesce((SELECT -sum(m.physical_delta) FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id AND m.type IN ('commit', 'transfer_out', 'transfer_in')), 0)",
        )));
        $this->assertTheTransfersMoveTheStock();
        $this->assertTheStockIsSpreadOverTheWarehouses();
    }

    /**
     * docs/features/stock-transfers/spec.md, "Dane demo": 1000 transfers in the proportions of the statuses, 1 to 20
     * lines, two warehouses each, created in the window, and the movements of each line exactly as its status says.
     */
    private function assertTheTransfersMoveTheStock(): void
    {
        $connection = $this->connection();
        self::assertSame(1000, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_transfer')));
        $statuses = [];
        foreach ($connection->fetchAllNumeric("SELECT status || CASE WHEN status = 'cancelled' AND dispatched_at IS NOT NULL THEN ':dispatched' ELSE '' END, count(*) FROM inventory_stock_transfer GROUP BY 1") as [$status, $count]) {
            $statuses[$this->text($status)] = $this->int($count);
        }
        self::assertEqualsWithDelta(700, $statuses['received'] ?? 0, 60);
        foreach (['in_transit', 'created'] as $status) {
            self::assertEqualsWithDelta(100, $statuses[$status] ?? 0, 35, $status);
        }
        foreach (['cancelled', 'cancelled:dispatched'] as $status) {
            self::assertEqualsWithDelta(50, $statuses[$status] ?? 0, 25, $status);
        }
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_transfer t
             WHERE t.line_count NOT BETWEEN 1 AND 20 OR t.line_count <> (SELECT count(*) FROM inventory_stock_transfer_line l WHERE l.transfer_id = t.id)
                OR t.total_quantity <> (SELECT sum(l.quantity) FROM inventory_stock_transfer_line l WHERE l.transfer_id = t.id)
                OR t.created_at <= ?::timestamptz - interval '90 days' OR coalesce(t.received_at, t.cancelled_at, t.dispatched_at, t.created_at) >= ?::timestamptz
                OR t.version <> 1 + (t.dispatched_at IS NOT NULL)::int + (t.status IN ('received', 'cancelled'))::int",
            [self::ANCHOR, self::ANCHOR],
        )));
        self::assertGreaterThan(1, $this->int($connection->fetchOne('SELECT count(DISTINCT line_count) FROM inventory_stock_transfer')));
        // Every line has the movements of its status: out of the source once dispatched, into the destination once
        // received, back into the source once cancelled in transit; and no other transfer movement exists.
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_transfer t JOIN inventory_stock_transfer_line l ON l.transfer_id = t.id
             CROSS JOIN LATERAL (SELECT 'MM-' || lpad(t.number::text, 6, '0') AS reference) r
             WHERE (SELECT count(*) FROM inventory_stock_movement m WHERE m.variant_id = l.variant_id AND m.reference = r.reference AND m.type = 'transfer_out'
                        AND m.physical_delta = -l.quantity AND m.warehouse_id = t.source_warehouse_id AND m.occurred_at = t.dispatched_at) <> (t.dispatched_at IS NOT NULL)::int
                OR (SELECT count(*) FROM inventory_stock_movement m WHERE m.variant_id = l.variant_id AND m.reference = r.reference AND m.type = 'transfer_in' AND m.physical_delta = l.quantity
                        AND m.warehouse_id = CASE WHEN t.status = 'received' THEN t.destination_warehouse_id ELSE t.source_warehouse_id END) <> (t.status = 'received' OR (t.status = 'cancelled' AND t.dispatched_at IS NOT NULL))::int",
        )));
        self::assertSame(
            $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_movement WHERE type IN ('transfer_out', 'transfer_in')")),
            $this->int($connection->fetchOne(
                "SELECT count(*) * 2 - count(*) FILTER (WHERE t.status = 'in_transit') FROM inventory_stock_transfer t JOIN inventory_stock_transfer_line l ON l.transfer_id = t.id WHERE t.dispatched_at IS NOT NULL",
            )),
        );
    }

    /**
     * X2 of docs/features/warehouses/spec.md: 100 warehouses MAG-001 to MAG-100 with the priorities 1 to 100; a variant
     * with units lies in 1, 2 or 3 of them (60/30/10), each opening with its own receipt; the commits of the window take
     * from the first of them by priority, so every warehouse holds what its movements add up to (S1 and the rule R1).
     */
    private function assertTheStockIsSpreadOverTheWarehouses(): void
    {
        $connection = $this->connection();
        self::assertSame(100, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_warehouse WHERE code ~ '^MAG-[0-9]{3}$' AND priority = CAST(substr(code, 5) AS int)")));
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM inventory_stock_item s WHERE s.physical <> coalesce((SELECT sum(w.physical) FROM inventory_warehouse_stock w WHERE w.variant_id = s.variant_id), 0)',
        )), 'S1: the warehouses of a variant hold its physical stock');
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_warehouse_stock s JOIN inventory_warehouse w ON w.id = s.warehouse_id WHERE s.physical <= 0 OR w.code !~ '^MAG-'")));
        // Each warehouse of a variant holds the sum of the movements that name it.
        self::assertSame(0, $this->int($connection->fetchOne(
            'SELECT count(*) FROM (SELECT variant_id, warehouse_id, sum(physical_delta) AS physical FROM inventory_stock_movement WHERE warehouse_id IS NOT NULL GROUP BY variant_id, warehouse_id) m
             FULL JOIN inventory_warehouse_stock s ON s.variant_id = m.variant_id AND s.warehouse_id = m.warehouse_id
             WHERE coalesce(m.physical, 0) <> coalesce(s.physical, 0)',
        )));
        // Receipts, commits and transfer movements name a warehouse, reservations and releases none; the commits the first warehouse of the variant by priority.
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_movement WHERE (warehouse_id IS NULL) = (type IN ('receipt', 'commit', 'transfer_out', 'transfer_in'))")));
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_movement m JOIN inventory_warehouse w ON w.id = m.warehouse_id
             WHERE m.type = 'commit' AND w.priority <> (SELECT min(f.priority) FROM inventory_stock_movement r JOIN inventory_warehouse f ON f.id = r.warehouse_id WHERE r.variant_id = m.variant_id AND r.type = 'receipt')",
        )));
        self::assertGreaterThan(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_movement WHERE type = 'commit'")));
        // The share of the variants with units by the number of the warehouses they open in (transfers and the restocks of
        // returns spread them further).
        $shares = [];
        foreach ($connection->fetchAllNumeric("SELECT n, count(*) FROM (SELECT count(*) AS n FROM inventory_stock_movement WHERE type = 'receipt' AND source = 'seed' AND warehouse_id IS NOT NULL AND physical_delta > 0 GROUP BY variant_id) t GROUP BY n") as [$n, $count]) {
            $shares[$this->int($n)] = $this->int($count);
        }
        ksort($shares);
        self::assertSame([1, 2, 3], array_keys($shares));
        $all = array_sum($shares);
        foreach ([1 => 60, 2 => 30, 3 => 10] as $n => $percent) {
            self::assertEqualsWithDelta($percent, 100 * $shares[$n] / $all, 4, \sprintf('%d warehouses', $n));
        }
    }

    public function testAnOrderPlacedAtTheStartOfTheWindowLeavesNoMovementBeforeTheOpeningBalance(): void
    {
        $this->generatedSteps();
        $this->succeeds('demo-data:orders');
        $connection = $this->connection();
        $window = "?::timestamptz - interval '90 days'";
        // Orders of the window moved to its very start: the receipt of the opening balance has that moment too, so the order of
        // the movements (moment, id) would depend on the hash in the id.
        $moved = $connection->executeStatement('UPDATE ordering_order SET placed_at = '.$window.' WHERE id IN (SELECT id FROM ordering_order WHERE placed_at > '.$window.' ORDER BY placed_at LIMIT 60)', [self::ANCHOR, self::ANCHOR]);
        self::assertSame(60, $moved);

        $this->succeeds('demo-data:stock');

        // The start of the window is the moment of the opening balance: an order placed then is of the archived ones.
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_reservation r JOIN ordering_order o ON o.id::text = r.reservation_key WHERE o.placed_at = '.$window, [self::ANCHOR])));
        self::assertSame(0, $this->int($connection->fetchOne(
            "SELECT count(*) FROM inventory_stock_item s JOIN LATERAL (SELECT m.type FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id ORDER BY m.occurred_at, m.id LIMIT 1) f ON true WHERE f.type <> 'receipt'",
        )));
    }

    public function testAboutEightPercentOfTheVariantsWithoutOrdersInTheWindowHaveNoStock(): void
    {
        $this->generatedSteps();
        $this->orderSteps();
        $connection = $this->connection();
        // Without orders: no movement but receipts and transfers. Without stock: not even a receipt (an empty record).
        $quiet = $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_item s WHERE NOT EXISTS (SELECT 1 FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id AND m.type NOT IN ('receipt', 'transfer_out', 'transfer_in'))"));
        $empty = $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_item s WHERE NOT EXISTS (SELECT 1 FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id)'));
        self::assertGreaterThan(1_000, $quiet);
        self::assertEqualsWithDelta(0.08, $empty / $quiet, 0.02);
        // A variant without stock has no movement (an empty record), one with stock its opening receipt; only all the
        // units of a variant in transit leave it with movements and no stock.
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_item s WHERE s.physical = 0 AND EXISTS (SELECT 1 FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id) AND NOT EXISTS (SELECT 1 FROM inventory_stock_transfer_line l WHERE l.variant_id = s.variant_id)')));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_item s WHERE s.physical > 0 AND NOT EXISTS (SELECT 1 FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id)')));
        self::assertSame(0, $this->int($connection->fetchOne("SELECT count(*) FROM inventory_stock_item s WHERE s.physical > 0 AND NOT EXISTS (SELECT 1 FROM inventory_stock_movement m WHERE m.variant_id = s.variant_id AND m.type = 'receipt')")));
        self::assertSame(0, $this->int($connection->fetchOne('SELECT count(*) FROM inventory_stock_item s JOIN catalog_product_variant v ON v.id = s.variant_id WHERE s.product_id IS DISTINCT FROM v.product_id')));
    }

    /**
     * @return array<string, string>
     */
    private function orderChecksums(): array
    {
        $tables = [
            'ordering_order' => ['t.id', "to_jsonb(t) - 'access_token' - 'idempotency_key'"],
            'ordering_order_line' => ['t.id', 't'],
            'ordering_order_status_change' => ['t.order_id, t.position', 't'],
            'payment_payment' => ['t.id', "to_jsonb(t) - 'idempotency_key'"],
            'pricing_discount_code_usage' => ['t.id', 't'],
            'inventory_stock_item' => ['t.variant_id', 't'],
            'inventory_reservation' => ['t.reservation_key', 't'],
            'inventory_reservation_line' => ['t.reservation_key, t.variant_id', 't'],
            'inventory_stock_movement' => ['t.id', 't'],
            'invoicing_invoice' => ['t.id', 't'],
            'review_product_review' => ['t.id', 't'],
            'review_product_rating' => ['t.product_id', 't'],
        ];
        $sums = [];
        foreach ($tables as $table => [$order, $row]) {
            $sums[$table] = $this->text($this->connection()->fetchOne(\sprintf("SELECT coalesce(md5(string_agg((%s)::text, '|' ORDER BY %s)), 'empty') FROM %s t", $row, $order, $table)));
        }
        self::assertNotContains('empty', $sums);

        return $sums;
    }

    /**
     * @return list<string>
     */
    private function secrets(): array
    {
        return array_map($this->text(...), $this->connection()->fetchFirstColumn(
            'SELECT idempotency_key FROM ordering_order UNION ALL SELECT access_token FROM ordering_order WHERE access_token IS NOT NULL UNION ALL SELECT idempotency_key FROM payment_payment',
        ));
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private static function directory(): string
    {
        return \dirname(__DIR__, 3).'/fixtures/demo-data';
    }
}
