<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Application\Command\RestockReturn;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Event\OrderReturned;
use App\Ordering\Application\Event\OrderShipped;
use App\Ordering\Application\Port\ReturnedVariantMissing;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\OrderCancelled;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\RefundNotPending;
use App\Ordering\Domain\ReturnNotRestockable;
use App\Ordering\Domain\StaffTransition;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Tests\Factory\DiscountCodeFactory;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Inventory\CatalogFixture;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\PickingPlans;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * ChangeOrderStatus, CompleteRefund and RestockReturn on shop_test with the Doctrine transports (the `test_messaging` kernel; rolled
 * back after each test): a shipment commits the reservation of the order (Inventory, nested), a cancellation releases
 * it, each with its history entry and its event in the outbox in one transaction; a stale version changes nothing.
 */
final class ChangeOrderStatusTest extends MessagingKernelTestCase
{
    use Factories;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->connection();
    }

    public function testShipCommitsTheReservationWithTheHistoryEntryAndOrderShippedInTheOutbox(): void
    {
        [$shoes, $orderId] = $this->paidOrder();

        $view = $this->change($orderId, StaffTransition::Ship, 2, 'Kurier DPD');

        self::assertSame(['shipped', 3], [$view->status, $view->version]);
        self::assertSame(['shipped', 3], $this->db->fetchNumeric('SELECT status, version FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame([3, 0], OrderingFixture::stock($this->db, $shoes), 'physical and reserved decrease by the units of the order');
        self::assertSame('committed', $this->db->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$orderId]));
        self::assertSame(['paid', 'shipped', 'staff', 'kc-staff-1', 'anna', 'Kurier DPD'], $this->lastHistoryEntry($orderId));
        // One event of an order with an email is two rows of the outbox: one for `events`, one for `notifications`.
        self::assertSame(2, $this->events(OrderShipped::class, $orderId));
    }

    public function testCancelReleasesTheReservationCreatesTheRefundAndWritesOrderCancelled(): void
    {
        [$shoes, $orderId] = $this->paidOrder();

        $view = $this->change($orderId, StaffTransition::Cancel, 2, 'Klient zrezygnował');

        self::assertSame(['cancelled', 'staff'], [$view->status, $view->cancellationReason]);
        self::assertSame(['cancelled', 'staff', 24_600], $this->db->fetchNumeric('SELECT status, cancellation_reason, refund_amount FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame([5, 0], OrderingFixture::stock($this->db, $shoes), 'reserved decreases, physical stays');
        self::assertSame('released', $this->db->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$orderId]));
        self::assertSame(['paid', 'cancelled', 'staff', 'kc-staff-1', 'anna', 'Klient zrezygnował'], $this->lastHistoryEntry($orderId));
        self::assertSame(2, $this->events(OrderCancelled::class, $orderId));
    }

    public function testDeliverAndReturnLeaveTheStockAsItIs(): void
    {
        [$shoes, $orderId] = $this->paidOrder();
        $this->change($orderId, StaffTransition::Ship, 2, null);

        $this->change($orderId, StaffTransition::Deliver, 3, null);
        $view = $this->change($orderId, StaffTransition::Return, 4, 'Zwrot towaru');

        self::assertSame(['returned', 5], [$view->status, $view->version]);
        self::assertSame([3, 0], OrderingFixture::stock($this->db, $shoes), 'the returned goods do not go back on the stock by themselves');
        self::assertSame(2, $this->events(OrderReturned::class, $orderId));
        self::assertSame(5, OrderingFixture::count($this->db, 'SELECT COUNT(*) FROM ordering_order_status_change WHERE order_id = ?', [$orderId]));
    }

    public function testAStaleVersionIsAConflictWithoutAnyChange(): void
    {
        [$shoes, $orderId] = $this->paidOrder();
        $before = $this->state($orderId, $shoes);

        $this->expectFailure(OrderModifiedConcurrently::class, fn () => $this->change($orderId, StaffTransition::Ship, 1, null));
        $this->expectFailure(OrderModifiedConcurrently::class, fn () => $this->change($orderId, StaffTransition::Cancel, 3, 'Brak towaru'));

        self::assertSame($before, $this->state($orderId, $shoes));
    }

    public function testCompleteRefundOnceThenRefundNotPendingAndAStaleVersionIsAConflict(): void
    {
        [$shoes, $orderId] = $this->paidOrder();
        $this->change($orderId, StaffTransition::Cancel, 2, 'Brak towaru');

        $this->expectFailure(OrderModifiedConcurrently::class, fn () => $this->completeRefund($orderId, 2));
        $view = $this->completeRefund($orderId, 3);
        $after = $this->state($orderId, $shoes);
        $this->expectFailure(RefundNotPending::class, fn () => $this->completeRefund($orderId, 4));

        self::assertSame(4, $view->version);
        self::assertNotNull($view->refund?->completedAt);
        self::assertSame(['kc-staff-2', 'bartek', 'Przelew wysłany'], $this->db->fetchNumeric('SELECT refund_completed_by_staff_id, refund_completed_by_username, refund_note FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame($after, $this->state($orderId, $shoes));
    }

    public function testCancelAndReturnByStaffKeepTheUsageOfTheDiscountCode(): void
    {
        // Q1: the refund of a paid order is after the discount already, so its usage stays.
        $code = DiscountCodeFactory::createOne(['code' => 'STAFF-Q1', 'value' => 10]);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new DoctrineDiscountCodeRepository($entityManager)->save($code);
        [, $cancelled] = $this->paidOrder('STAFF-Q1');
        [, $returned] = $this->paidOrder('STAFF-Q1');

        $this->change($cancelled, StaffTransition::Cancel, 2, 'Klient zrezygnował');
        $this->change($returned, StaffTransition::Ship, 2, null);
        $this->change($returned, StaffTransition::Return, 3, 'Zwrot towaru');

        self::assertSame(
            [[$cancelled, true], [$returned, true]],
            $this->db->fetchAllNumeric('SELECT order_id, released_at IS NULL FROM pricing_discount_code_usage WHERE code_id = ? ORDER BY order_id = ? DESC', [$code->id()->toString(), $cancelled]),
        );
    }

    public function testCancelOfANewOrderReleasesTheReservationAndTheUsageOfTheCodeWithoutARefund(): void
    {
        $code = DiscountCodeFactory::createOne(['code' => 'STAFF-NEW', 'value' => 10]);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        new DoctrineDiscountCodeRepository($entityManager)->save($code);
        [$shoes, $orderId] = $this->placedOrder('STAFF-NEW');

        $view = $this->change($orderId, StaffTransition::Cancel, 1, 'Klient prosi o anulowanie');

        self::assertSame(['cancelled', 'staff', null, null], [$view->status, $view->cancellationReason, $view->paidAt, $view->refund]);
        self::assertSame(['cancelled', 'staff', null, null, 2], $this->db->fetchNumeric('SELECT status, cancellation_reason, paid_at, refund_amount, version FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame([5, 0], OrderingFixture::stock($this->db, $shoes));
        self::assertSame('released', $this->db->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$orderId]));
        self::assertSame([false], $this->db->fetchFirstColumn('SELECT released_at IS NULL FROM pricing_discount_code_usage WHERE order_id = ?', [$orderId]), 'the usage of the code is released, as by the expiry');
        self::assertSame(0, OrderingFixture::count($this->db, 'SELECT COUNT(*) FROM ordering_unpaid_order_claim WHERE order_id = ?', [$orderId]));
        self::assertSame(['new', 'cancelled', 'staff', 'kc-staff-1', 'anna', 'Klient prosi o anulowanie'], $this->lastHistoryEntry($orderId));
        self::assertSame(2, $this->events(OrderCancelled::class, $orderId));
    }

    public function testRestockReturnReceivesTheFitPiecesOnTheStockOfTheStaffMemberWithTheOrderInTheMovement(): void
    {
        [$shoes, $orderId] = $this->returnedOrder();
        $outbox = $this->rows('outbox');

        $view = $this->restock($orderId, 4, [new ReturnLine($shoes, 1)], 'Jedna para zniszczona');

        self::assertSame(5, $view->version);
        self::assertSame('returned', $view->status);
        self::assertSame([4, 0], OrderingFixture::stock($this->db, $shoes), 'one of the two shipped pieces is back');
        self::assertSame(
            ['receipt', 1, 'Zwrot 1 zamówienia '.$view->number, 'return:'.$this->returnIdOf($orderId).':'.$shoes, 'staff', 'kc-staff-1', 'anna'],
            $this->db->fetchNumeric("SELECT type, physical_delta, note, reference, source, actor_id, actor_name FROM inventory_stock_movement WHERE variant_id = ? AND source = 'staff'", [$shoes]),
        );
        self::assertSame(['Jedna para zniszczona', 'kc-staff-1', 'anna'], $this->db->fetchNumeric('SELECT restock_note, restocked_by_staff_id, restocked_by_username FROM ordering_order_return WHERE order_id = ?', [$orderId]));
        self::assertSame(4, OrderingFixture::count($this->db, 'SELECT COUNT(*) FROM ordering_order_status_change WHERE order_id = ?', [$orderId]), 'no history entry of a status');
        self::assertSame($outbox, $this->rows('outbox'), 'no event');
    }

    public function testRestockOfNothingReceivesNoStockAndASecondRestockOrAStaleVersionChangesNothing(): void
    {
        [$shoes, $orderId] = $this->returnedOrder();
        $movements = OrderingFixture::count($this->db, 'SELECT COUNT(*) FROM inventory_stock_movement WHERE variant_id = ?', [$shoes]);

        $this->expectFailure(OrderModifiedConcurrently::class, fn () => $this->restock($orderId, 3, [new ReturnLine($shoes, 2)], null));
        $view = $this->restock($orderId, 4, [new ReturnLine($shoes, 0)], null);
        $after = $this->state($orderId, $shoes);
        $this->expectFailure(ReturnNotRestockable::class, fn () => $this->restock($orderId, 5, [new ReturnLine($shoes, 2)], null));

        self::assertSame(5, $view->version);
        self::assertSame([3, 0], OrderingFixture::stock($this->db, $shoes));
        self::assertSame($movements, OrderingFixture::count($this->db, 'SELECT COUNT(*) FROM inventory_stock_movement WHERE variant_id = ?', [$shoes]));
        self::assertSame($after, $this->state($orderId, $shoes));
    }

    public function testEachReturnOfAnOrderIsRestockedOnItsOwnOnTheStockOnce(): void
    {
        [$shoes, $orderId] = $this->paidOrder();
        $this->change($orderId, StaffTransition::Ship, 2, null);
        $this->change($orderId, StaffTransition::Deliver, 3, null);
        $first = $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 4, 'Jedna para', 'kc-staff-1', 'anna', null, [], [new ReturnLine($shoes, 1)]));
        self::assertInstanceOf(BackofficeOrderView::class, $first);
        self::assertSame('delivered', $first->status, 'a part of a delivered order leaves its status');
        $second = $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 5, 'Reszta', 'kc-staff-1', 'anna'));
        self::assertInstanceOf(BackofficeOrderView::class, $second);
        self::assertSame(['returned', 2], [$second->status, \count($second->returns)]);
        [$firstId, $secondId] = [$second->returns[0]->returnId, $second->returns[1]->returnId];

        $this->restock($orderId, 6, [new ReturnLine($shoes, 1)], null, $firstId);
        $this->expectFailure(ReturnNotRestockable::class, fn () => $this->restock($orderId, 7, [new ReturnLine($shoes, 1)], null, $firstId));
        $view = $this->restock($orderId, 7, [new ReturnLine($shoes, 1)], null, $secondId);

        self::assertSame(8, $view->version);
        self::assertSame([5, 0], OrderingFixture::stock($this->db, $shoes), 'both pieces are back, once each');
        self::assertSame(['Zwrot 1 zamówienia '.$view->number, 'Zwrot 2 zamówienia '.$view->number], $this->db->fetchFirstColumn("SELECT note FROM inventory_stock_movement WHERE variant_id = ? AND source = 'staff' ORDER BY note", [$shoes]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lineNames(): iterable
    {
        yield 'a line with a variant label' => ['42', '%s (42)'];
        yield 'a line without a variant label' => ['', '%s'];
    }

    #[DataProvider('lineNames')]
    public function testRestockOfAVariantDeletedFromTheCatalogueIsRefusedBeforeAnyReceipt(string $label, string $name): void
    {
        [$shoes, $orderId, $product] = $this->returnedOrder();
        CatalogFixture::delete($this->db, [$product]);
        $this->db->executeStatement('UPDATE ordering_order_line SET variant_label = ? WHERE order_id = ?', [$label, $orderId]);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $before = $this->state($orderId, $shoes);

        $productName = $this->db->fetchOne('SELECT product_name FROM ordering_order_line WHERE order_id = ?', [$orderId]);
        \assert(\is_string($productName));

        $missing = $this->expectFailure(ReturnedVariantMissing::class, fn () => $this->restock($orderId, 4, [new ReturnLine($shoes, 1)], null));
        $view = $this->restock($orderId, 4, [new ReturnLine($shoes, 0)], null);

        self::assertSame(\sprintf('Tych produktów nie ma już w katalogu: %s. Przy tych pozycjach wpisz 0.', \sprintf($name, $productName)), $missing->getMessage());

        self::assertSame($before['stock'], OrderingFixture::stock($this->db, $shoes));
        self::assertSame(5, $view->version, 'a restock of 0 pieces of it closes the return');
    }

    /**
     * @return array{string, string, string} the variant (5 units, 2 shipped by the order, so 3 on the stock), the id of
     *                                       the order, shipped and returned (version 4), and the id of the product
     */
    private function returnedOrder(): array
    {
        [$shoes, $orderId, $product] = $this->paidOrder();
        $this->change($orderId, StaffTransition::Ship, 2, null);
        $this->change($orderId, StaffTransition::Return, 3, 'Paczka wróciła');
        self::assertSame([3, 0], OrderingFixture::stock($this->db, $shoes));

        return [$shoes, $orderId, $product];
    }

    /**
     * @param list<ReturnLine> $lines
     */
    private function restock(string $orderId, int $version, array $lines, ?string $note, ?string $returnId = null): BackofficeOrderView
    {
        $view = $this->dispatch(new RestockReturn($orderId, $returnId ?? $this->returnIdOf($orderId), $version, Warehouse::MAIN_ID, $lines, $note, 'kc-staff-1', 'anna'));
        self::assertInstanceOf(BackofficeOrderView::class, $view);

        return $view;
    }

    /**
     * @return array{string, string, string} the variant (5 units, 2 reserved by the order), the id of the order, placed and
     *                                       paid (version 2), and the id of the product, with the discount code if one is given (10 %)
     */
    private function paidOrder(?string $discountCode = null): array
    {
        [$shoes, $orderId, $total, $product] = $this->placedOrder($discountCode);
        $this->dispatch(new MarkOrderPaid($orderId, Uuid::v7()->toRfc4122(), $total, 'PLN', new \DateTimeImmutable()));
        self::assertSame([5, 2], OrderingFixture::stock($this->db, $shoes));

        return [$shoes, $orderId, $product];
    }

    /**
     * @return array{string, string, int, string} the variant (5 units, 2 reserved by the order), the id of the new
     *                                            order (version 1), its gross total and the id of the product, with
     *                                            the discount code if one is given (10 %)
     */
    private function placedOrder(?string $discountCode = null): array
    {
        [$shoes, $product] = OrderingFixture::variant($this->db, 10_000, 5);
        $cart = CartFixture::cart($this->db, expiresAt: '+3 days', lines: [[$shoes, 2]]);
        $total = null === $discountCode ? 2 * 12_300 : 2 * 12_300 - 2_460;
        $placed = $this->dispatch(new PlaceOrder(CartReference::guest($cart), 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($this->db), $total, OrderingFixture::expectedOfCart($this->db, $cart), 'key-'.$cart, $discountCode));
        self::assertInstanceOf(PlacedOrder::class, $placed);

        return [$shoes, $placed->order->orderId, $total, $product];
    }

    private function change(string $orderId, StaffTransition $transition, int $version, ?string $note): BackofficeOrderView
    {
        $view = $this->dispatch(new ChangeOrderStatus($orderId, $transition, $version, $note, 'kc-staff-1', 'anna', null, StaffTransition::Ship === $transition ? PickingPlans::of(self::getContainer(), $orderId) : []));
        self::assertInstanceOf(BackofficeOrderView::class, $view);

        return $view;
    }

    /**
     * The id of the first return of the order.
     */
    private function returnIdOf(string $orderId): string
    {
        $id = $this->db->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ? ORDER BY sequence LIMIT 1', [$orderId]);
        \assert(\is_string($id));

        return $id;
    }

    private function completeRefund(string $orderId, int $version): BackofficeOrderView
    {
        $view = $this->dispatch(new CompleteRefund($orderId, $version, 'Przelew wysłany', 'kc-staff-2', 'bartek'));
        self::assertInstanceOf(BackofficeOrderView::class, $view);

        return $view;
    }

    private function dispatch(object $command): mixed
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus->dispatch($command)->last(HandledStamp::class)?->getResult();
    }

    /**
     * @param class-string<\Throwable> $expected
     *
     * @return \Throwable the failure, of the expected class
     */
    private function expectFailure(string $expected, \Closure $action): \Throwable
    {
        try {
            $action();
        } catch (\Throwable $failed) {
            self::assertInstanceOf($expected, $failed);

            return $failed;
        }
        self::fail('Expected '.$expected);
    }

    /**
     * @return list<mixed> from, to, actor, staff id, staff name and note of the newest entry of the history
     */
    private function lastHistoryEntry(string $orderId): array
    {
        $row = $this->db->fetchNumeric('SELECT from_status, to_status, actor_type, staff_id, staff_username, note FROM ordering_order_status_change WHERE order_id = ? ORDER BY position DESC LIMIT 1', [$orderId]);
        self::assertIsArray($row);

        return $row;
    }

    private function events(string $class, string $orderId): int
    {
        return OrderingFixture::count(
            $this->db,
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox' AND position(? IN body) > 0 AND position(? IN body) > 0",
            // The body escapes the backslashes of the class name.
            [addslashes($class), $orderId],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $orderId, string $variant): array
    {
        return [
            'order' => $this->db->fetchAssociative('SELECT * FROM ordering_order WHERE id = ?', [$orderId]),
            'returns' => $this->db->fetchAllAssociative('SELECT * FROM ordering_order_return WHERE order_id = ? ORDER BY sequence', [$orderId]),
            'history' => $this->db->fetchAllAssociative('SELECT * FROM ordering_order_status_change WHERE order_id = ? ORDER BY position', [$orderId]),
            'stock' => OrderingFixture::stock($this->db, $variant),
            'reservation' => $this->db->fetchOne('SELECT status FROM inventory_reservation WHERE reservation_key = ?', [$orderId]),
            'outbox' => $this->rows('outbox'),
        ];
    }
}
