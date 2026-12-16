<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\CancellationReason;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\IdempotencyKeyReused;
use App\Ordering\Domain\LineAmounts;
use App\Ordering\Domain\Money;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDelivery;
use App\Ordering\Domain\OrderDeliveryShare;
use App\Ordering\Domain\OrderDiscount;
use App\Ordering\Domain\OrderDiscountKind;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\OrderStatusChange;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\PaymentResult;
use App\Ordering\Domain\PriceCopy;
use App\Ordering\Domain\ProductId;
use App\Ordering\Domain\PromotionCopy;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnRestock;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\StatusActor;
use App\Ordering\Domain\TrackingNumber;
use App\Ordering\Domain\TrackingNumberNotChangeable;
use App\Ordering\Domain\VariantId;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderNumbers;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalOrderPersonalData;
use App\Ordering\Infrastructure\Persistence\Doctrine\DoctrineOrderRepository;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Unit\Ordering\OrderExamples;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * DoctrineOrderRepository and the Ordering schema on shop_test (rolled back after each test): the mapping (also of the
 * payment cycle), the CHECK constraints and unique indexes that refuse direct SQL breaking the rules, and the number sequence.
 */
final class DoctrineOrderRepositoryTest extends KernelTestCase
{
    private const string RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e1';
    private const string TOKEN = 'dGhpcy1pcy1hLXRva2VuLW9mLXRoZS1ndWVzdC0xMjM';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private DoctrineOrderRepository $orders;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->orders = new DoctrineOrderRepository($entityManager);
    }

    public function testAnOrderIsStoredAndReadBackWithEveryCopy(): void
    {
        $order = $this->order('key-1', OrderOwner::customer('kc-sub-1'));
        $this->orders->add($order);
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());

        self::assertSame($order->number()->toString(), $stored->number()->toString());
        self::assertSame('kc-sub-1', $stored->owner()->customerId());
        self::assertSame(['jan@example.com', 'Jan Kowalski', '+48600100200'], [$stored->contact()->email()->toString(), $stored->contact()->fullName(), $stored->contact()->phone()]);
        self::assertSame(['Długa 1', '00-950', 'Warszawa', 'PL'], [$stored->shippingAddress()?->street(), $stored->shippingAddress()?->postalCode(), $stored->shippingAddress()?->city(), $stored->shippingAddress()?->country()]);
        self::assertSame(
            array_map(self::lineData(...), $order->lines()),
            array_map(self::lineData(...), $stored->lines()),
            'the lines in their positions with the copied names and prices',
        );
        self::assertSame([77_800, 63_626, 14_174], [$stored->totals()->gross()->amount(), $stored->totals()->net()->amount(), $stored->totals()->vat()->amount()]);
        self::assertSame('key-1', $stored->idempotencyKey()->toString());
        self::assertTrue($stored->isReplayOf($order->requestFingerprint()));
        self::assertEquals($order->placedAt(), $stored->placedAt());
        self::assertSame(1, $stored->version());
        self::assertSame([], $stored->releaseEvents());

        $row = $this->connection->fetchAssociative('SELECT owner_type, total_net, total_vat, total_gross, currency, country, request_fingerprint FROM ordering_order WHERE id = ?', [$order->id()->toString()]);
        self::assertSame(['owner_type' => 'customer', 'total_net' => 63_626, 'total_vat' => 14_174, 'total_gross' => 77_800, 'currency' => 'PLN', 'country' => 'PL', 'request_fingerprint' => $order->requestFingerprint()->toString()], $row);
        $line = $this->connection->fetchAssociative('SELECT position, quantity, unit_net, unit_vat, unit_gross, vat_rate_bp, tax_class, line_net, line_vat, line_gross FROM ordering_order_line WHERE order_id = ? ORDER BY position LIMIT 1', [$order->id()->toString()]);
        self::assertSame(['position' => 0, 'quantity' => 2, 'unit_net' => 30_000, 'unit_vat' => 6_900, 'unit_gross' => 36_900, 'vat_rate_bp' => 2300, 'tax_class' => 'standard', 'line_net' => 60_000, 'line_vat' => 13_800, 'line_gross' => 73_800], $line);
    }

    public function testBillingDetailsAreStoredAndReadBackAndAnOrderWithoutThemHasNone(): void
    {
        $with = $this->order('key-billing', billing: BillingDetails::of('company', 'Firma Żółw', '5260250274', 'Polna 2', '31-000', 'Kraków'));
        $without = $this->order('key-no-billing');
        $this->orders->add($with);
        $this->orders->add($without);
        $this->entityManager->clear();

        $billing = $this->orders->get($with->id())->billingDetails();

        self::assertNotNull($billing);
        self::assertSame(['company', 'Firma Żółw', '5260250274', 'Polna 2', '31-000', 'Kraków'], [$billing->type(), $billing->name(), $billing->nip(), $billing->street(), $billing->postalCode(), $billing->city()]);
        self::assertNull($this->orders->get($without->id())->billingDetails());
        self::assertNull($this->connection->fetchOne('SELECT billing_details FROM ordering_order WHERE id = ?', [$without->id()->toString()]), 'SQL NULL, not JSON null');
    }

    public function testAnAnonymizedOrderIsReadBackWithAnEmptyPostalCodeNotThePaddingOfTheColumn(): void
    {
        $order = $this->order('key-anonymized', OrderOwner::guest());
        $this->orders->add($order);
        $this->entityManager->clear();
        new DbalOrderPersonalData($this->connection)->anonymizePlacedBefore(new \DateTimeImmutable('2100-01-01 00:00:00+00:00'), 999_999);

        $stored = $this->orders->get($order->id());

        self::assertSame(['', '', ''], [$stored->shippingAddress()?->street(), $stored->shippingAddress()?->postalCode(), $stored->shippingAddress()?->city()]);
    }

    public function testAnOrderWithACodeAndAPromotionIsStoredAndReadBackWithTheirCopies(): void
    {
        $base = $this->order('key-discount');
        $promotion = PromotionCopy::of(Uuid::v7()->toRfc4122(), 'Jesień -20%', 20, 46_125);
        $price = PriceCopy::of(30_000, 6_900, 36_900, 2300, 'standard', Currency::PLN);
        $order = Order::place($base->id(), $base->number(), $base->owner(), $base->accessToken(), $base->contact(), $base->shippingAddress(), [
            OrderLine::of(VariantId::fromString(Uuid::v7()->toRfc4122()), ProductId::fromString(Uuid::v7()->toRfc4122()), 'Buty Asfalt', 'czarne, 42', 2, $price, LineAmounts::of(7_380, 54_000, 12_420, 66_420, Currency::PLN), $promotion),
            OrderLine::of(VariantId::fromString(Uuid::v7()->toRfc4122()), ProductId::fromString(Uuid::v7()->toRfc4122()), 'Mapa Gorce', '', 1, PriceCopy::of(1_626, 374, 2_000, 2300, 'standard', Currency::PLN), LineAmounts::of(200, 1_463, 337, 1_800, Currency::PLN), null),
        ], OrderDiscount::of('WITAJ10', OrderDiscountKind::Percent, 10, Money::of(7_580, Currency::PLN)), OrderExamples::freeDelivery(), $base->idempotencyKey(), $base->requestFingerprint(), $base->placedAt());
        $this->orders->add($order);
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());

        self::assertEquals($order->discount(), $stored->discount());
        self::assertEquals($order->lines(), $stored->lines(), 'the stored values of the lines, the discounts and the promotion copy');
        self::assertSame([68_220, 55_463, 12_757], [$stored->totals()->gross()->amount(), $stored->totals()->net()->amount(), $stored->totals()->vat()->amount()]);
        self::assertSame(
            ['discount_code' => 'WITAJ10', 'discount_kind' => 'percent', 'discount_value' => 10, 'discount_gross' => 7_580, 'total_gross' => 68_220],
            $this->connection->fetchAssociative('SELECT discount_code, discount_kind, discount_value, discount_gross, total_gross FROM ordering_order WHERE id = ?', [$order->id()->toString()]),
        );
        self::assertSame(
            [[7_380, 54_000, 12_420, 66_420, $promotion->promotionId(), 'Jesień -20%', 20, 46_125], [200, 1_463, 337, 1_800, null, null, null, null]],
            $this->connection->fetchAllNumeric('SELECT discount_gross, line_net, line_vat, line_gross, promotion_id, promotion_name, promotion_percent_off, regular_unit_gross FROM ordering_order_line WHERE order_id = ? ORDER BY position', [$order->id()->toString()]),
        );
    }

    public function testAnOrderWithADeliveryIsStoredAndReadBackWithTheCopyOfTheMethodAndItsShares(): void
    {
        $delivery = OrderDelivery::of(OrderExamples::DELIVERY_METHOD, 'Kurier standardowy', 'https://tracking.example.com/{numer}', 1_999, [
            OrderDeliveryShare::of(2300, 1_948, 1_584, 364, Currency::PLN),
            OrderDeliveryShare::of(0, 51, 51, 0, Currency::PLN),
        ], Currency::PLN);
        $order = $this->order('key-delivery', delivery: $delivery);
        $this->orders->add($order);
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());

        self::assertEquals($delivery, $stored->delivery());
        self::assertSame([77_800 + 1_999, 77_800, 63_626 + 1_635, 14_174 + 364], [$stored->totals()->gross()->amount(), $stored->totals()->goodsGross()->amount(), $stored->totals()->net()->amount(), $stored->totals()->vat()->amount()]);
        self::assertSame(
            ['delivery_method_id' => OrderExamples::DELIVERY_METHOD, 'delivery_method_name' => 'Kurier standardowy', 'delivery_tracking_url_template' => 'https://tracking.example.com/{numer}', 'delivery_gross' => 1_999, 'delivery_net' => 1_635, 'delivery_vat' => 364, 'total_gross' => 79_799, 'tracking_number' => null],
            $this->connection->fetchAssociative('SELECT delivery_method_id, delivery_method_name, delivery_tracking_url_template, delivery_gross, delivery_net, delivery_vat, total_gross, tracking_number FROM ordering_order WHERE id = ?', [$order->id()->toString()]),
        );
        self::assertSame(
            [[0, 51, 51, 0], [2300, 1_948, 1_584, 364]],
            $this->connection->fetchAllNumeric('SELECT vat_rate_bp, gross, net, vat FROM ordering_order_delivery_vat WHERE order_id = ? ORDER BY vat_rate_bp', [$order->id()->toString()]),
        );
    }

    public function testAFreeDeliveryHasItsMethodAndNoShares(): void
    {
        $order = $this->order('key-free-delivery');
        $this->orders->add($order);
        $this->entityManager->clear();

        self::assertEquals(OrderExamples::freeDelivery(), $this->orders->get($order->id())->delivery());
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM ordering_order_delivery_vat WHERE order_id = ?', [$order->id()->toString()]));
    }

    public function testAnOrderStoredWithoutADeliveryIsReadWithNoneAndChangesAsBefore(): void
    {
        $id = OrderingFixture::order($this->connection, paid: true);

        $stored = $this->orders->get(OrderId::fromString($id));

        self::assertNull($stored->delivery());
        self::assertSame([1_230, 1_230], [$stored->totals()->gross()->amount(), $stored->totals()->goodsGross()->amount()]);
        $stored->ship(StaffActor::of('kc-staff', 'magazyn'), null, null, new \DateTimeImmutable());
        $this->orders->save($stored);
        $this->entityManager->clear();
        self::assertSame(['shipped', null, null, 0, 0, 0], $this->connection->fetchNumeric('SELECT status, delivery_method_id, delivery_method_name, delivery_gross, delivery_net, delivery_vat FROM ordering_order WHERE id = ?', [$id]));
    }

    public function testAnOrderWithoutACodeHasNoDiscountColumnsAndLinesWithoutDiscount(): void
    {
        $order = $this->order('key-no-discount');
        $this->orders->add($order);
        $this->entityManager->clear();

        self::assertNull($this->orders->get($order->id())->discount());
        self::assertSame([null, null, null, null], $this->connection->fetchNumeric('SELECT discount_code, discount_kind, discount_value, discount_gross FROM ordering_order WHERE id = ?', [$order->id()->toString()]));
        self::assertSame([0, 0, 0], $this->connection->fetchFirstColumn('SELECT discount_gross FROM ordering_order_line WHERE order_id = ? ORDER BY position', [$order->id()->toString()]));
    }

    public function testAGuestOrderHasNoCustomer(): void
    {
        $order = $this->order('key-guest');
        $this->orders->add($order);
        $this->entityManager->clear();

        self::assertTrue($this->orders->get($order->id())->owner()->isGuest());
        self::assertSame(['guest', null], $this->connection->fetchNumeric('SELECT owner_type, customer_id FROM ordering_order WHERE id = ?', [$order->id()->toString()]));
    }

    public function testTheAccessTokenOfAGuestAndTheDeadlineAreStored(): void
    {
        $guest = $this->order('key-guest');
        $customer = $this->order('key-customer', OrderOwner::customer('kc-sub-1'));
        $this->orders->add($guest);
        $this->orders->add($customer);
        $this->entityManager->clear();

        $storedGuest = $this->orders->get($guest->id());
        $storedCustomer = $this->orders->get($customer->id());

        self::assertSame(self::TOKEN, $storedGuest->accessToken()?->toString());
        self::assertNull($storedCustomer->accessToken());
        self::assertEquals($guest->paymentDeadline(), $storedGuest->paymentDeadline());
        self::assertSame(OrderStatus::New, $storedGuest->status());
        self::assertNull($storedGuest->paidAt());
        self::assertNull($storedGuest->paymentId());
        self::assertNull($storedGuest->cancelledAt());
        self::assertNull($storedGuest->cancellationReason());
        self::assertSame(
            ['access_token' => self::TOKEN, 'deadline' => 1800],
            $this->connection->fetchAssociative('SELECT access_token, EXTRACT(EPOCH FROM payment_deadline - placed_at)::int AS deadline FROM ordering_order WHERE id = ?', [$guest->id()->toString()]),
        );
    }

    public function testSaveWritesThePaymentAndRaisesTheVersion(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->entityManager->clear();
        $stored = $this->orders->get($order->id());
        $paidAt = new \DateTimeImmutable('@'.(time() + 60));
        $paymentId = Uuid::v7()->toRfc4122();

        self::assertSame(PaymentResult::Paid, $stored->markPaid(PaymentId::fromString($paymentId), 77_800, 'PLN', $stored->placedAt(), $paidAt));
        $this->orders->save($stored);
        $this->entityManager->clear();

        $again = $this->orders->get($order->id());
        self::assertSame(OrderStatus::Paid, $again->status());
        self::assertEquals($paidAt, $again->paidAt());
        self::assertSame($paymentId, $again->paymentId()?->toString());
        self::assertSame(2, $again->version());
        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM ordering_order WHERE id = ?', [$order->id()->toString()]));
    }

    public function testSaveWritesTheCancellation(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->entityManager->clear();
        $stored = $this->orders->get($order->id());
        $cancelledAt = $stored->expiryDueAt();

        $stored->expireUnpaid($cancelledAt);
        $this->orders->save($stored);
        $this->entityManager->clear();

        $again = $this->orders->get($order->id());
        self::assertSame(OrderStatus::Cancelled, $again->status());
        self::assertEquals($cancelledAt, $again->cancelledAt());
        self::assertSame(CancellationReason::PaymentTimeout, $again->cancellationReason());
        self::assertSame(['cancelled', 'payment_timeout'], $this->connection->fetchNumeric('SELECT status, cancellation_reason FROM ordering_order WHERE id = ?', [$order->id()->toString()]));
    }

    public function testTheNumberSetAtTheShipmentIsReadBackAndTheCorrectionsAreStored(): void
    {
        $order = $this->order('key-tracking');
        $this->orders->add($order);
        $id = $order->id();
        $placedAt = $order->placedAt();
        $anna = StaffActor::of('kc-staff-1', 'anna');
        $this->change($id, static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $placedAt, $placedAt->modify('+1 minute')));
        $this->entityManager->clear();
        self::assertNull($this->orders->get($id)->trackingNumber());

        $this->change($id, static fn (Order $o) => $o->ship($anna, null, TrackingNumber::fromString('JJD0002-4455'), $placedAt->modify('+60 minutes')));
        $this->entityManager->clear();

        $shipped = $this->orders->get($id);
        self::assertSame('JJD0002-4455', $shipped->trackingNumber()?->toString());
        self::assertSame('JJD0002-4455', $this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$id->toString()]));
        self::assertSame(3, $shipped->version());

        $this->change($id, static fn (Order $o) => $o->changeTrackingNumber(TrackingNumber::fromString('XY-9')));
        $this->entityManager->clear();
        $replaced = $this->orders->get($id);
        self::assertSame('XY-9', $replaced->trackingNumber()?->toString());
        self::assertSame(4, $replaced->version(), 'the correction raises the version');
        self::assertCount(\count($shipped->history()), $replaced->history(), 'and adds no entry of the history');

        $this->change($id, static fn (Order $o) => $o->changeTrackingNumber(null));
        $this->entityManager->clear();
        self::assertNull($this->orders->get($id)->trackingNumber());
        self::assertNull($this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$id->toString()]) ?: null);
    }

    public function testAShipmentWithoutANumberStoresNone(): void
    {
        $order = $this->order('key-no-tracking');
        $this->orders->add($order);
        $id = $order->id();
        $placedAt = $order->placedAt();
        $this->change($id, static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $placedAt, $placedAt->modify('+1 minute')));
        $this->change($id, static fn (Order $o) => $o->ship(StaffActor::of('kc-staff-1', 'anna'), null, null, $placedAt->modify('+60 minutes')));
        $this->entityManager->clear();

        self::assertNull($this->orders->get($id)->trackingNumber());
        self::assertNull($this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$id->toString()]) ?: null);
    }

    public function testTheNumberOfAnOrderThatIsNotShippedIsNotChangedAndNothingIsStored(): void
    {
        $order = $this->order('key-not-shipped');
        $this->orders->add($order);
        $this->entityManager->clear();

        try {
            $this->change($order->id(), static fn (Order $o) => $o->changeTrackingNumber(TrackingNumber::fromString('AB-1')));
            self::fail('Expected TrackingNumberNotChangeable.');
        } catch (TrackingNumberNotChangeable) {
            $this->addToAssertionCount(1);
        }
        $this->entityManager->clear();
        self::assertNull($this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$order->id()->toString()]) ?: null);
    }

    public function testSaveAppendsTheHistoryAndWritesTheLifecycleAndTheRefund(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $id = $order->id();
        $placedAt = $order->placedAt();
        $paymentId = Uuid::v7()->toRfc4122();
        $anna = StaffActor::of('kc-staff-1', 'anna');
        $bartek = StaffActor::of('kc-staff-2', 'bartek');
        $at = static fn (int $minutes): \DateTimeImmutable => $placedAt->modify(\sprintf('+%d minutes', $minutes));

        // The payment state column (the filter of the panel list) follows every save, never only the placement.
        $states = [$this->paymentStateOf($id)];
        $this->change($id, static fn (Order $o) => $o->markPaid(PaymentId::fromString($paymentId), 77_800, 'PLN', $placedAt, $at(1)));
        $states[] = $this->paymentStateOf($id);
        $this->change($id, static fn (Order $o) => $o->ship($anna, null, null, $at(60)));
        $this->change($id, static fn (Order $o) => $o->deliver($anna, 'Odebrane', $at(120)));
        $this->change($id, static fn (Order $o) => $o->registerReturn(OrderReturnId::fromString(self::RETURN), $bartek, 'Paczka wróciła', $at(180)));
        $states[] = $this->paymentStateOf($id);
        $this->change($id, static fn (Order $o) => $o->completeRefund($bartek, 'Przelew', $at(240), OrderReturnId::fromString(self::RETURN)));
        $states[] = $this->paymentStateOf($id);
        $this->entityManager->clear();
        self::assertSame(['awaiting', 'paid', 'refund_pending', 'refunded'], $states);

        $stored = $this->orders->get($id);
        self::assertSame(OrderStatus::Returned, $stored->status());
        self::assertEquals([$at(60), $at(120), $at(180)], [$stored->shippedAt(), $stored->deliveredAt(), $stored->returnedAt()]);
        self::assertSame(6, $stored->version());
        self::assertNull($stored->refund(), 'the refund of a return is the one of the return');
        $refund = $stored->returnOf(OrderReturnId::fromString(self::RETURN))?->refund();
        self::assertNotNull($refund);
        self::assertSame([77_800, 'PLN', 'Przelew'], [$refund->amount()->amount(), $refund->amount()->currency()->value, $refund->note()]);
        self::assertEquals([$at(180)->modify('+14 days'), $at(240), $bartek], [$refund->dueAt(), $refund->completedAt(), $refund->completedBy()]);
        self::assertEquals([
            new OrderStatusChange(null, OrderStatus::New, $placedAt, StatusActor::customer(), null),
            new OrderStatusChange(OrderStatus::New, OrderStatus::Paid, $at(1), StatusActor::system(), null),
            new OrderStatusChange(OrderStatus::Paid, OrderStatus::Shipped, $at(60), StatusActor::staff($anna), null),
            new OrderStatusChange(OrderStatus::Shipped, OrderStatus::Delivered, $at(120), StatusActor::staff($anna), 'Odebrane'),
            new OrderStatusChange(OrderStatus::Delivered, OrderStatus::Returned, $at(180), StatusActor::staff($bartek), 'Paczka wróciła'),
        ], $stored->history());
        self::assertSame(
            [[0, null, 'new', 'customer', null, null], [1, 'new', 'paid', 'system', null, null], [2, 'paid', 'shipped', 'staff', 'kc-staff-1', 'anna'], [3, 'shipped', 'delivered', 'staff', 'kc-staff-1', 'anna'], [4, 'delivered', 'returned', 'staff', 'kc-staff-2', 'bartek']],
            $this->connection->fetchAllNumeric('SELECT position, from_status, to_status, actor_type, staff_id, staff_username FROM ordering_order_status_change WHERE order_id = ? ORDER BY position', [$id->toString()]),
        );
    }

    public function testACancellationByStaffKeepsThePaymentAndCreatesTheRefund(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->change($order->id(), static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $o->placedAt(), $o->placedAt()));
        $cancelledAt = $order->placedAt()->modify('+1 hour');

        $this->change($order->id(), static fn (Order $o) => $o->cancel(StaffActor::of('kc-staff-1', 'anna'), 'Brak towaru', $cancelledAt));
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());
        self::assertSame([OrderStatus::Cancelled, CancellationReason::Staff], [$stored->status(), $stored->cancellationReason()]);
        self::assertNotNull($stored->paidAt());
        self::assertTrue($stored->refund()?->isPending());
        self::assertSame(
            ['cancelled', 'staff', 77_800, null, null, null, null],
            $this->connection->fetchNumeric('SELECT status, cancellation_reason, refund_amount, refund_completed_at, refund_completed_by_staff_id, refund_completed_by_username, refund_note FROM ordering_order WHERE id = ?', [$order->id()->toString()]),
        );
    }

    public function testACancellationByStaffBeforeThePaymentIsStoredWithoutARefund(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);

        $this->change($order->id(), static fn (Order $o) => $o->cancel(StaffActor::of('kc-staff-1', 'anna'), 'Klient prosi o anulowanie', $o->placedAt()->modify('+5 minutes')));
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());
        self::assertSame([OrderStatus::Cancelled, CancellationReason::Staff, null, null], [$stored->status(), $stored->cancellationReason(), $stored->paidAt(), $stored->refund()]);
        self::assertSame(
            ['cancelled', 'staff', null, null, null],
            $this->connection->fetchNumeric('SELECT status, cancellation_reason, paid_at, payment_id, refund_amount FROM ordering_order WHERE id = ?', [$order->id()->toString()]),
        );
    }

    public function testTheReturnRestockIsStoredInTheRowOfTheReturnAndReadBack(): void
    {
        $order = $this->returnedOrder();
        $lines = $order->lines();
        $at = $order->placedAt()->modify('+1 day');
        $anna = StaffActor::of('kc-staff-1', 'anna');

        $this->change($order->id(), static fn (Order $o) => $o->restockReturn($anna, OrderReturnId::fromString(self::RETURN), [new ReturnedQuantity($lines[2]->variantId(), 1), new ReturnedQuantity($lines[0]->variantId(), 2)], 'Mapa zniszczona', $at));
        $this->entityManager->clear();

        $restock = $this->orders->get($order->id())->returnOf(OrderReturnId::fromString(self::RETURN))?->restock();
        self::assertEquals(ReturnRestock::of($at, $anna, 'Mapa zniszczona', [$lines[0]->variantId()->toString() => 2, $lines[2]->variantId()->toString() => 1]), $restock);
        $stored = $this->connection->fetchNumeric('SELECT restock_lines, restocked_by_staff_id, restocked_by_username FROM ordering_order_return WHERE id = ?', [self::RETURN]);
        self::assertIsArray($stored);
        self::assertIsString($stored[0]);
        self::assertSame(
            [[['quantity' => 2, 'variantId' => $lines[0]->variantId()->toString()], ['quantity' => 1, 'variantId' => $lines[2]->variantId()->toString()]], 'kc-staff-1', 'anna'],
            [json_decode($stored[0], true), $stored[1], $stored[2]],
        );
    }

    public function testThePiecesAndTheRefundOfAPartialReturnAreStoredInTheRowOfTheReturnAndReadBack(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $lines = $order->lines();
        $anna = StaffActor::of('kc-staff-1', 'anna');
        $this->change($order->id(), static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $o->placedAt(), $o->placedAt()));
        $this->change($order->id(), static fn (Order $o) => $o->ship($anna, null, null, $o->placedAt()->modify('+1 hour')));
        $this->change($order->id(), static fn (Order $o) => $o->deliver($anna, null, $o->placedAt()->modify('+90 minutes')));

        $this->change($order->id(), static fn (Order $o) => $o->registerReturn(OrderReturnId::fromString(self::RETURN), $anna, 'Wróciła mapa', $o->placedAt()->modify('+2 hours'), [new ReturnedQuantity($lines[2]->variantId(), 1)]));
        $this->entityManager->clear();

        $return = $this->orders->get($order->id())->returnOf(OrderReturnId::fromString(self::RETURN));
        \assert(null !== $return);
        self::assertSame([$lines[2]->variantId()->toString() => 1], $return->quantities());
        $line = $lines[2];
        self::assertSame(intdiv(2 * $line->lineGross()->amount() + $line->quantity(), 2 * $line->quantity()), $return->refund()->amount()->amount(), 'one piece of the line, half up');
        $row = $this->connection->fetchNumeric('SELECT lines, refund_amount, sequence FROM ordering_order_return WHERE id = ?', [self::RETURN]);
        self::assertIsArray($row);
        self::assertIsString($row[0]);
        self::assertSame([[['quantity' => 1, 'variantId' => $lines[2]->variantId()->toString()]], $return->refund()->amount()->amount(), 1], [json_decode($row[0], true), $row[1], $row[2]]);
    }

    public function testTheReturnsOfAnOrderAreStoredEachInItsRowAndTheRefundOfTheCancellationStaysEmpty(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $lines = $order->lines();
        $anna = StaffActor::of('kc-staff-1', 'anna');
        $this->change($order->id(), static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $o->placedAt(), $o->placedAt()));
        $this->change($order->id(), static fn (Order $o) => $o->ship($anna, null, null, $o->placedAt()->modify('+1 hour')));
        $this->change($order->id(), static fn (Order $o) => $o->deliver($anna, null, $o->placedAt()->modify('+2 hours')));
        $this->change($order->id(), static fn (Order $o) => $o->registerReturn(OrderReturnId::fromString(self::RETURN), $anna, 'Pierwszy', $o->placedAt()->modify('+3 hours'), [new ReturnedQuantity($lines[2]->variantId(), 1)]));
        $this->change($order->id(), static fn (Order $o) => $o->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e2'), $anna, 'Drugi', $o->placedAt()->modify('+4 hours'), [new ReturnedQuantity($lines[0]->variantId(), 1)]));
        $this->entityManager->clear();

        $stored = $this->orders->get($order->id());

        self::assertSame(OrderStatus::Delivered, $stored->status());
        self::assertSame([1, 2], array_map(static fn ($return): int => $return->sequence(), $stored->returns()));
        self::assertNull($stored->refund());
        self::assertNull($this->connection->fetchOne('SELECT refund_amount FROM ordering_order WHERE id = ?', [$order->id()->toString()]));
        self::assertSame(2, $this->connection->fetchOne('SELECT COUNT(*) FROM ordering_order_return WHERE order_id = ?', [$order->id()->toString()]));
        $summary = $this->connection->fetchNumeric('SELECT pending_refund_amount FROM ordering_order WHERE id = ?', [$order->id()->toString()]);
        self::assertIsArray($summary);
        self::assertSame(array_sum(array_map(static fn ($return): int => $return->refund()->amount()->amount(), $stored->returns())), $summary[0], 'the summary of the pending refunds adds the refunds of the returns up');
    }

    public function testARestockOfNothingIsStoredAsAnEmptyListAndReadBack(): void
    {
        $order = $this->returnedOrder();

        $this->change($order->id(), static fn (Order $o) => $o->restockReturn(StaffActor::of('kc-staff-1', 'anna'), OrderReturnId::fromString(self::RETURN), [], null, $o->placedAt()->modify('+1 day')));
        $this->entityManager->clear();

        self::assertSame([], $this->orders->get($order->id())->returnOf(OrderReturnId::fromString(self::RETURN))?->restock()?->quantities());
        self::assertSame(['[]', null], $this->connection->fetchNumeric('SELECT restock_lines, restock_note FROM ordering_order_return WHERE id = ?', [self::RETURN]));
    }

    public function testLockReadsTheOrderAsCommittedAlsoWhenItsRecordIsInTheIdentityMap(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $id = $order->id()->toString();
        $read = $this->orders->get($order->id());
        // Another transaction pays the order meanwhile (direct SQL, the record stays in the identity map).
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'paid', paid_at = now(), payment_id = gen_random_uuid(), version = version + 1 WHERE id = ?", [$id]);
        $this->connection->executeStatement("INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (?, 1, 'new', 'paid', now(), 'system')", [$id]);

        $locked = $this->entityManager->wrapInTransaction(fn (): Order => $this->orders->lock($order->id()));

        self::assertSame([OrderStatus::New, 1], [$read->status(), $read->version()]);
        self::assertSame([OrderStatus::Paid, 2], [$locked->status(), $locked->version()]);
        self::assertCount(2, $locked->history());
    }

    public function testGetReadsTheOrderAsCommittedAlsoWhenItsRecordIsInTheIdentityMap(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $id = $order->id()->toString();
        $read = $this->orders->get($order->id());
        // Another transaction pays the order meanwhile (direct SQL, the record stays in the identity map).
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'paid', paid_at = now(), payment_id = gen_random_uuid(), version = version + 1 WHERE id = ?", [$id]);

        $again = $this->orders->get($order->id());

        self::assertSame([OrderStatus::New, 1], [$read->status(), $read->version()]);
        self::assertSame([OrderStatus::Paid, 2], [$again->status(), $again->version()]);
    }

    public function testLockOfAnOrderNotInTheIdentityMapReadsIt(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->entityManager->clear();

        $locked = $this->entityManager->wrapInTransaction(fn (): Order => $this->orders->lock($order->id()));

        self::assertSame([OrderStatus::New, 1], [$locked->status(), $locked->version()]);
        self::assertCount(1, $locked->history());
    }

    public function testLockOfAnUnknownOrderIsNotFound(): void
    {
        $this->expectException(OrderNotFound::class);

        $this->entityManager->wrapInTransaction(fn (): Order => $this->orders->lock(OrderId::fromString(Uuid::v7()->toRfc4122())));
    }

    public function testFindByIdempotencyKeyGivesTheOrderOfTheKeyOnly(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->entityManager->clear();

        self::assertSame($order->id()->toString(), $this->orders->findByIdempotencyKey(IdempotencyKey::fromString('key-1'))?->id()->toString());
        self::assertNull($this->orders->findByIdempotencyKey(IdempotencyKey::fromString('key-2')));
    }

    public function testAnUnknownOrderIsNotFound(): void
    {
        $this->expectException(OrderNotFound::class);

        $this->orders->get(OrderId::fromString(Uuid::v7()->toRfc4122()));
    }

    public function testASecondOrderWithTheKeyOfAnotherIsIdempotencyKeyReused(): void
    {
        $this->orders->add($this->order('key-1'));

        $this->expectException(IdempotencyKeyReused::class);

        $this->orders->add($this->order('key-1'));
    }

    public function testSaveOfAnOrderReadAtAnOlderVersionIsRefused(): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $this->entityManager->clear();
        $stale = $this->orders->get($order->id());
        $this->connection->executeStatement('UPDATE ordering_order SET version = version + 1 WHERE id = ?', [$order->id()->toString()]);
        $this->entityManager->clear();

        $stale->expireUnpaid($stale->expiryDueAt());

        $this->expectException(OrderModifiedConcurrently::class);
        $this->orders->save($stale);
    }

    public function testTheNumberSequenceStartsAt100001AndCountsUp(): void
    {
        self::assertSame([100001, 100001, 1], $this->connection->fetchNumeric("SELECT start_value, min_value, increment_by FROM pg_sequences WHERE sequencename = 'ordering_order_number_seq'"));

        $numbers = new DbalOrderNumbers($this->connection);
        $first = $numbers->next()->toString();
        $second = $numbers->next()->toString();

        self::assertMatchesRegularExpression('/^R-1[0-9]{5,}$/', $first);
        self::assertGreaterThanOrEqual(OrderNumber::FIRST, (int) substr($first, 2));
        self::assertSame((int) substr($first, 2) + 1, (int) substr($second, 2));
    }

    /**
     * @return iterable<string, array{string, string}> the statement and the SQLSTATE PostgreSQL refuses it with
     */
    public static function rowsBreakingTheRules(): iterable
    {
        yield 'guest with a customer id' => ["UPDATE ordering_order SET customer_id = 'kc-sub-1' WHERE id = :id", '23514'];
        yield 'customer without a customer id' => ["UPDATE ordering_order SET owner_type = 'customer' WHERE id = :id", '23514'];
        yield 'guest without an access token' => ['UPDATE ordering_order SET access_token = NULL WHERE id = :id', '23514'];
        yield 'customer with an access token' => ["UPDATE ordering_order SET owner_type = 'customer', customer_id = 'kc-sub-1' WHERE id = :id", '23514'];
        yield 'no deadline' => ['UPDATE ordering_order SET payment_deadline = NULL WHERE id = :id', '23502'];
        yield 'paid without paid_at' => ["UPDATE ordering_order SET status = 'paid', payment_id = gen_random_uuid() WHERE id = :id", '23514'];
        yield 'paid without payment_id' => ["UPDATE ordering_order SET status = 'paid', paid_at = now() WHERE id = :id", '23514'];
        yield 'new with paid_at and payment_id' => ['UPDATE ordering_order SET paid_at = now(), payment_id = gen_random_uuid() WHERE id = :id', '23514'];
        yield 'paid_at without payment_id' => ["UPDATE ordering_order SET status = 'paid', paid_at = now() WHERE id = :id", '23514'];
        yield 'shipped without paid_at' => ["UPDATE ordering_order SET status = 'shipped', shipped_at = now() WHERE id = :id", '23514'];
        yield 'shipped without shipped_at' => ["UPDATE ordering_order SET status = 'shipped', paid_at = now(), payment_id = gen_random_uuid() WHERE id = :id", '23514'];
        yield 'paid with shipped_at' => ["UPDATE ordering_order SET status = 'paid', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now() WHERE id = :id", '23514'];
        yield 'shipped with delivered_at' => ["UPDATE ordering_order SET status = 'shipped', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now(), delivered_at = now() WHERE id = :id", '23514'];
        yield 'returned without returned_at' => ["UPDATE ordering_order SET status = 'returned', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now() WHERE id = :id", '23514'];
        yield 'a refund in the row of a returned order' => ["UPDATE ordering_order SET status = 'returned', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now(), returned_at = now(), refund_amount = 1230, refund_due_at = now() WHERE id = :id", '23514'];
        yield 'a refund without its reason' => ['UPDATE ordering_order SET refund_amount = 1230, refund_due_at = now() WHERE id = :id', '23514'];
        yield 'a refund without its due date' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', paid_at = now(), payment_id = gen_random_uuid(), refund_amount = 1230 WHERE id = :id", '23514'];
        yield 'a cancellation by staff after the payment without its refund' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', paid_at = now(), payment_id = gen_random_uuid() WHERE id = :id", '23514'];
        yield 'a cancellation by staff without paid_at' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', refund_amount = 1230, refund_due_at = now() WHERE id = :id", '23514'];
        yield 'an expired order with paid_at' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'payment_timeout', paid_at = now(), payment_id = gen_random_uuid() WHERE id = :id", '23514'];
        yield 'a refund completed without the staff member' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', paid_at = now(), payment_id = gen_random_uuid(), refund_amount = 1230, refund_due_at = now(), refund_completed_at = now() WHERE id = :id", '23514'];
        yield 'a refund note while pending' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', paid_at = now(), payment_id = gen_random_uuid(), refund_amount = 1230, refund_due_at = now(), refund_note = 'x' WHERE id = :id", '23514'];
        yield 'a history entry of staff without the staff member' => ["INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (:id, 5, 'paid', 'shipped', now(), 'staff')", '23514'];
        yield 'a history entry of the system with a staff member' => ["INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type, staff_id, staff_username) VALUES (:id, 5, 'new', 'paid', now(), 'system', 'kc', 'anna')", '23514'];
        yield 'a history entry of an unknown actor' => ["INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (:id, 5, 'new', 'paid', now(), 'robot')", '23514'];
        yield 'a history position twice' => ["INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (:id, 0, 'new', 'paid', now(), 'system')", '23505'];
        yield 'a history entry of no order' => ["INSERT INTO ordering_order_status_change (order_id, position, from_status, to_status, occurred_at, actor_type) VALUES (gen_random_uuid(), 0, NULL, 'new', now(), 'customer')", '23503'];
        yield 'cancelled without cancelled_at' => ["UPDATE ordering_order SET status = 'cancelled', cancellation_reason = 'payment_timeout' WHERE id = :id", '23514'];
        yield 'cancelled without a reason' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now() WHERE id = :id", '23514'];
        yield 'new with cancelled_at and a reason' => ["UPDATE ordering_order SET cancelled_at = now(), cancellation_reason = 'payment_timeout' WHERE id = :id", '23514'];
        yield 'net + vat is not gross' => ['UPDATE ordering_order SET total_gross = total_gross + 1 WHERE id = :id', '23514'];
        yield 'quantity 0' => ['UPDATE ordering_order_line SET quantity = 0 WHERE order_id = :id', '23514'];
        yield 'quantity 100' => ['UPDATE ordering_order_line SET quantity = 100 WHERE order_id = :id', '23514'];
        yield 'a number twice' => ['UPDATE ordering_order SET number = (SELECT number FROM ordering_order WHERE id <> :id LIMIT 1) WHERE id = :id', '23505'];
        yield 'a key twice' => ['UPDATE ordering_order SET idempotency_key = (SELECT idempotency_key FROM ordering_order WHERE id <> :id LIMIT 1) WHERE id = :id', '23505'];
        yield 'a position twice' => ['UPDATE ordering_order_line SET position = 0 WHERE order_id = :id', '23505'];
        yield 'a variant twice' => ['UPDATE ordering_order_line SET variant_id = (SELECT variant_id FROM ordering_order_line WHERE order_id = :id AND position = 0) WHERE order_id = :id', '23505'];
        yield 'a line of no order' => ['UPDATE ordering_order_line SET order_id = gen_random_uuid() WHERE order_id = :id', '23503'];
        yield 'an order deleted with its lines' => ['DELETE FROM ordering_order WHERE id = :id', '23503'];
        yield 'a discount code without its amount' => ["UPDATE ordering_order SET discount_code = 'WITAJ10', discount_kind = 'percent', discount_value = 10 WHERE id = :id", '23514'];
        yield 'a discount amount without its code' => ['UPDATE ordering_order SET discount_gross = 100 WHERE id = :id', '23514'];
        yield 'a discount of an unknown kind' => ["UPDATE ordering_order SET discount_code = 'WITAJ10', discount_kind = 'free', discount_value = 10, discount_gross = 100 WHERE id = :id", '23514'];
        yield 'a discount of no grosz' => ["UPDATE ordering_order SET discount_code = 'WITAJ10', discount_kind = 'percent', discount_value = 10, discount_gross = 0 WHERE id = :id", '23514'];
        yield 'a negative discount of a line' => ['UPDATE ordering_order_line SET discount_gross = -1 WHERE order_id = :id', '23514'];
        yield 'a line without a discount value' => ['UPDATE ordering_order_line SET discount_gross = NULL WHERE order_id = :id', '23502'];
        yield 'a promotion without its name' => ['UPDATE ordering_order_line SET promotion_id = gen_random_uuid(), promotion_percent_off = 20, regular_unit_gross = 100 WHERE order_id = :id', '23514'];
        yield 'a promotion name without the promotion' => ["UPDATE ordering_order_line SET promotion_name = 'Jesień' WHERE order_id = :id", '23514'];
        yield 'paid with a refund' => ["UPDATE ordering_order SET status = 'paid', paid_at = now(), payment_id = gen_random_uuid(), refund_amount = 1230, refund_due_at = now() WHERE id = :id", '23514'];
        yield 'a return of no order' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at) VALUES (gen_random_uuid(), gen_random_uuid(), 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now())", '23503'];
        yield 'a return without its pieces' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[]', 100, now())", '23514'];
        yield 'a return sequence of 0' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at) VALUES (gen_random_uuid(), :id, 0, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now())", '23514'];
        yield 'a return refund completed without the staff member' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, refund_completed_at) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), now())", '23514'];
        yield 'a return refund note while pending' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, refund_note) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), 'x')", '23514'];
        yield 'a return restock without its staff member' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, restocked_at, restock_lines) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), now(), '[]')", '23514'];
        yield 'a return restock note without a restock' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, restock_note) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), 'x')", '23514'];
        yield 'restock lines of a return that are not a list' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, restocked_at, restocked_by_staff_id, restocked_by_username, restock_lines) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), now(), 'kc', 'anna', '{}')", '23514'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rowsOfTheLifecycle(): iterable
    {
        yield 'cancelled by staff after the payment, with its refund' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff', paid_at = now(), payment_id = gen_random_uuid(), refund_amount = 1230, refund_due_at = now() + interval '14 days' WHERE id = :id"];
        yield 'cancelled by staff before the payment, without a refund' => ["UPDATE ordering_order SET status = 'cancelled', cancelled_at = now(), cancellation_reason = 'staff' WHERE id = :id"];
        yield 'delivered' => ["UPDATE ordering_order SET status = 'delivered', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now(), delivered_at = now() WHERE id = :id"];
        yield 'delivered with a pending return' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now())"];
        yield 'a return with its refund completed and its goods restocked' => ["INSERT INTO ordering_order_return (id, order_id, sequence, registered_at, staff_id, staff_username, note, lines, refund_amount, refund_due_at, refund_completed_at, refund_completed_by_staff_id, refund_completed_by_username, refund_note, restocked_at, restocked_by_staff_id, restocked_by_username, restock_note, restock_lines) VALUES (gen_random_uuid(), :id, 1, now(), 'kc', 'anna', 'x', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]', 100, now(), now(), 'kc', 'anna', 'Przelew', now(), 'kc', 'anna', 'Ok', '[{\"variantId\": \"0192f0c4-7c1a-7c4e-9a6e-000000000001\", \"quantity\": 1}]')"];
        yield 'returned without a refund in the row of the order' => ["UPDATE ordering_order SET status = 'returned', paid_at = now(), payment_id = gen_random_uuid(), shipped_at = now(), returned_at = now() WHERE id = :id"];
        yield 'a copy of a discount code' => ["UPDATE ordering_order SET discount_code = 'MINUS50', discount_kind = 'amount', discount_value = 5000, discount_gross = 5000 WHERE id = :id"];
    }

    #[DataProvider('rowsOfTheLifecycle')]
    public function testDirectSqlOfTheLifecycleIsAccepted(string $sql): void
    {
        $order = $this->order('key-1');
        $this->orders->add($order);

        self::assertSame(1, $this->connection->executeStatement($sql, ['id' => $order->id()->toString()]));
    }

    #[DataProvider('rowsBreakingTheRules')]
    public function testDirectSqlBreakingTheRulesIsRefused(string $sql, string $sqlState): void
    {
        $this->orders->add($this->order('key-other'));
        $order = $this->order('key-1');
        $this->orders->add($order);

        try {
            $this->connection->executeStatement($sql, ['id' => $order->id()->toString()]);
            self::fail('Expected PostgreSQL to refuse the statement.');
        } catch (DriverException $refused) {
            self::assertSame($sqlState, $refused->getSQLState(), $refused->getMessage());
        }
    }

    /**
     * A stored order brought to returned through the domain (paid, shipped, returned).
     */
    private function returnedOrder(): Order
    {
        $order = $this->order('key-1');
        $this->orders->add($order);
        $anna = StaffActor::of('kc-staff-1', 'anna');
        $this->change($order->id(), static fn (Order $o) => $o->markPaid(PaymentId::fromString(Uuid::v7()->toRfc4122()), 77_800, 'PLN', $o->placedAt(), $o->placedAt()));
        $this->change($order->id(), static fn (Order $o) => $o->ship($anna, null, null, $o->placedAt()->modify('+1 hour')));
        $this->change($order->id(), static fn (Order $o) => $o->registerReturn(OrderReturnId::fromString(self::RETURN), $anna, 'Paczka wróciła', $o->placedAt()->modify('+2 hours')));

        return $order;
    }

    private function paymentStateOf(OrderId $id): mixed
    {
        return $this->connection->fetchOne('SELECT payment_state FROM ordering_order WHERE id = ?', [$id->toString()]);
    }

    /**
     * Reads the order as a command does, changes it and saves it.
     *
     * @param \Closure(Order): mixed $change
     */
    private function change(OrderId $id, \Closure $change): void
    {
        $order = $this->orders->get($id);
        $change($order);
        $this->orders->save($order);
    }

    private function order(string $key, ?OrderOwner $owner = null, ?OrderDelivery $delivery = null, ?BillingDetails $billing = null): Order
    {
        $contact = Contact::of(EmailAddress::fromString('jan@example.com'), 'Jan Kowalski', '600 100 200');
        $address = ShippingAddress::inPoland('Długa 1', '00-950', 'Warszawa');

        $owner ??= OrderOwner::guest();

        return Order::place(
            OrderId::fromString(Uuid::v7()->toRfc4122()),
            new DbalOrderNumbers($this->connection)->next(),
            $owner,
            $owner->isGuest() ? AccessToken::fromString(self::TOKEN) : null,
            $contact,
            $address,
            [
                OrderLine::of(VariantId::fromString(Uuid::v7()->toRfc4122()), ProductId::fromString(Uuid::v7()->toRfc4122()), 'Buty Asfalt', 'czarne, 42', 2, PriceCopy::of(30_000, 6_900, 36_900, 2300, 'standard', Currency::PLN), OrderExamples::undiscounted(PriceCopy::of(30_000, 6_900, 36_900, 2300, 'standard', Currency::PLN), 2), null),
                OrderLine::of(VariantId::fromString(Uuid::v7()->toRfc4122()), ProductId::fromString(Uuid::v7()->toRfc4122()), 'Mapa Gorce', '', 1, PriceCopy::of(1_626, 374, 2_000, 2300, 'standard', Currency::PLN), OrderExamples::undiscounted(PriceCopy::of(1_626, 374, 2_000, 2300, 'standard', Currency::PLN), 1), null),
                OrderLine::of(VariantId::fromString(Uuid::v7()->toRfc4122()), ProductId::fromString(Uuid::v7()->toRfc4122()), 'Książka', '', 1, PriceCopy::of(2_000, 0, 2_000, 0, 'zero', Currency::PLN), OrderExamples::undiscounted(PriceCopy::of(2_000, 0, 2_000, 0, 'zero', Currency::PLN), 1), null),
            ],
            null,
            $delivery ?? OrderExamples::freeDelivery(),
            IdempotencyKey::fromString($key),
            RequestFingerprint::of('guest:'.$key, $contact, $address, 77_800),
            new \DateTimeImmutable('@'.time()),
            $billing,
        );
    }

    /**
     * @return list<int|string>
     */
    private static function lineData(OrderLine $line): array
    {
        $unit = $line->unitPrice();

        return [$line->variantId()->toString(), $line->productId()->toString(), $line->productName(), $line->variantLabel(), $line->quantity(), $unit->net()->amount(), $unit->vat()->amount(), $unit->gross()->amount(), $unit->vatRateBp(), $unit->taxClass()];
    }
}
