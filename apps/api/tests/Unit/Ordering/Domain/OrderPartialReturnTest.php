<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\AccessToken;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\Currency;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\LineAmounts;
use App\Ordering\Domain\Money;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDiscount;
use App\Ordering\Domain\OrderDiscountKind;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderLine;
use App\Ordering\Domain\OrderNumber;
use App\Ordering\Domain\OrderOwner;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\OrderTransitionNotAllowed;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\PriceCopy;
use App\Ordering\Domain\ProductId;
use App\Ordering\Domain\RequestFingerprint;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A return of some of the goods (F8 and D7 of docs/features/invoicing/spec.md, P1, P3 and P4 of
 * docs/features/order-management/spec.md): the returned quantities of the lines (0 to the ordered one, at least one
 * above 0) are kept in the order, the refund is the value of the returned goods (the gross of a line after the
 * discount × returned / ordered, rounded half up; the full quantity is the full value), the delivery comes back only
 * with everything, and the restock takes at most the returned pieces.
 */
final class OrderPartialReturnTest extends TestCase
{
    private const string SHOES = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string CAP = '0192f0c4-7c1a-7c4e-9a6e-000000000002';
    private const string OTHER = '0192f0c4-7c1a-7c4e-9a6e-000000000099';
    private const string RETURNED_AT = '2026-11-08 11:00:00+00:00';

    public function testAReturnOfSomeGoodsRefundsTheirValueWithoutTheDelivery(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        $order->registerReturn(self::staff(), 'Jedna para', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::SHOES, 1)]);

        self::assertSame(OrderStatus::Returned, $order->status());
        self::assertSame(12_300, $order->refund()?->amount()->amount());
        self::assertSame([self::SHOES => 1], $order->returnedQuantities());
        self::assertSame(1, $order->returnedQuantityOf(VariantId::fromString(self::SHOES)));
        self::assertSame(0, $order->returnedQuantityOf(VariantId::fromString(self::CAP)));
        self::assertFalse($order->isReturnedInFull());
    }

    public function testAReturnOfEveryPieceRefundsTheTotalWithTheDelivery(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        $order->registerReturn(self::staff(), 'Wszystko', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::CAP, 1), self::quantity(self::SHOES, 2)]);

        self::assertSame(OrderExamples::TOTAL + OrderExamples::DELIVERY_COST, $order->refund()?->amount()->amount());
        self::assertSame([self::SHOES => 2, self::CAP => 1], $order->returnedQuantities());
        self::assertTrue($order->isReturnedInFull());
    }

    public function testAReturnWithoutQuantitiesIsOfTheWholeOrder(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        $order->registerReturn(self::staff(), 'Zwrot', new \DateTimeImmutable(self::RETURNED_AT));

        self::assertSame(OrderExamples::TOTAL + OrderExamples::DELIVERY_COST, $order->refund()?->amount()->amount());
        self::assertSame([self::SHOES => 2, self::CAP => 1], $order->returnedQuantities());
        self::assertTrue($order->isReturnedInFull());
    }

    public function testAnOrderNotReturnedHasNoReturnedQuantities(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        self::assertNull($order->returnedQuantities());
        self::assertSame(0, $order->returnedQuantityOf(VariantId::fromString(self::SHOES)));
        self::assertFalse($order->isReturnedInFull());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function shares(): iterable
    {
        // A line of 2 at 51,00 zł with 1,99 zł of the discount: 100,01 zł; half of it is 50,005 zł.
        yield 'a half grosz rounds up' => [1, 5_001];
        yield 'the full quantity is the full value' => [2, 10_001];
    }

    #[DataProvider('shares')]
    public function testTheShareOfADiscountedLineIsRoundedHalfUp(int $returned, int $refund): void
    {
        $order = self::discounted();

        $order->registerReturn(self::staff(), 'Zwrot', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::SHOES, $returned)]);

        self::assertSame($refund, $order->refund()?->amount()->amount());
        self::assertSame($refund, $order->returnedGrossOf($order->lines()[0]), 'the refund of the line is the one of the order');
    }

    public function testTheRefundIsTheReturnedGrossOfTheLinesAndTheDeliveryOnlyWithEverything(): void
    {
        $partly = self::delivered(OrderExamples::paidDelivery());
        $partly->registerReturn(self::staff(), 'Jedna para', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::SHOES, 1)]);
        $fully = self::delivered(OrderExamples::paidDelivery());
        $fully->registerReturn(self::staff(), 'Wszystko', new \DateTimeImmutable(self::RETURNED_AT));

        self::assertSame([12_300, 0], array_map($partly->returnedGrossOf(...), $partly->lines()));
        self::assertFalse($partly->isDeliveryReturned());
        self::assertSame(array_map(static fn (OrderLine $line): int => $line->lineGross()->amount(), $fully->lines()), array_map($fully->returnedGrossOf(...), $fully->lines()));
        self::assertTrue($fully->isDeliveryReturned());
        self::assertFalse(self::delivered(OrderExamples::paidDelivery())->isDeliveryReturned());
    }

    public function testTheRefundOfAReturnIsQuotedBeforeItIsRegistered(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        self::assertSame(14_300, $order->returnRefund([self::quantity(self::SHOES, 1), self::quantity(self::CAP, 1)])->amount());
        self::assertSame(OrderExamples::TOTAL + OrderExamples::DELIVERY_COST, $order->returnRefund(null)->amount());
        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertNull($order->refund());
    }

    public function testAReturnIsNotQuotedForAnOrderTheStatusOfWhichDoesNotAllowIt(): void
    {
        $order = OrderExamples::placed();

        $this->expectException(OrderTransitionNotAllowed::class);
        $order->returnRefund([self::quantity(self::SHOES, 1)]);
    }

    /**
     * @return iterable<string, array{list<array{string, int}>, ?int, string, string}>
     */
    public static function wrongQuantities(): iterable
    {
        yield 'more than ordered' => [[[self::SHOES, 3]], 0, 'quantity', 'Podaj liczbę sztuk od 0 do ilości z zamówienia.'];
        yield 'below zero' => [[[self::SHOES, 1], [self::CAP, -1]], 1, 'quantity', 'Podaj liczbę sztuk od 0 do ilości z zamówienia.'];
        yield 'a variant of no line' => [[[self::OTHER, 1]], 0, 'variantId', 'Ten wariant nie należy do zamówienia.'];
        yield 'a variant twice' => [[[self::SHOES, 1], [self::SHOES, 1]], 1, 'variantId', 'Wariant może wystąpić na liście tylko raz.'];
        yield 'nothing returned' => [[[self::SHOES, 0], [self::CAP, 0]], null, '', 'Zwróć co najmniej jedną sztukę.'];
        yield 'an empty list' => [[], null, '', 'Zwróć co najmniej jedną sztukę.'];
    }

    /**
     * @param list<array{string, int}> $quantities
     */
    #[DataProvider('wrongQuantities')]
    public function testWrongQuantitiesAreRefusedAtTheirPlaceAndChangeNothing(array $quantities, ?int $index, string $field, string $message): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());

        try {
            $order->registerReturn(self::staff(), 'Zwrot', new \DateTimeImmutable(self::RETURNED_AT), array_map(static fn (array $q): ReturnedQuantity => self::quantity($q[0], $q[1]), $quantities));
            self::fail('Wrong quantities must be refused.');
        } catch (InvalidReturnQuantities $e) {
            self::assertSame([$index, $field, $message], [$e->index, $e->field, $e->getMessage()]);
        }
        self::assertSame(OrderStatus::Delivered, $order->status());
        self::assertNull($order->refund());
        self::assertNull($order->returnedQuantities());
        self::assertSame([], $order->releaseEvents());
    }

    public function testTheRestockTakesAtMostTheReturnedPieces(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());
        $order->registerReturn(self::staff(), 'Jedna para', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::SHOES, 1)]);
        $restockedAt = new \DateTimeImmutable(self::RETURNED_AT)->modify('+1 hour');

        foreach ([[self::SHOES, 2], [self::CAP, 1]] as [$variantId, $pieces]) {
            try {
                $order->restockReturn(self::staff(), [self::quantity($variantId, $pieces)], null, $restockedAt);
                self::fail('A restock of more than the returned pieces must be refused.');
            } catch (InvalidOrderInput $e) {
                self::assertSame('Podaj liczbę sztuk od 0 do zwróconej ilości.', $e->getMessage());
            }
        }
        self::assertNull($order->restock());

        $order->restockReturn(self::staff(), [self::quantity(self::SHOES, 1), self::quantity(self::CAP, 0)], null, $restockedAt);
        self::assertSame([self::SHOES => 1], $order->restock()?->quantities());
    }

    public function testReconstituteKeepsTheReturnedQuantities(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());
        $order->registerReturn(self::staff(), 'Jedna para', new \DateTimeImmutable(self::RETURNED_AT), [self::quantity(self::SHOES, 1)]);

        $copy = OrderExamples::copy($order, 7);

        self::assertSame([self::SHOES => 1], $copy->returnedQuantities());
        self::assertFalse($copy->isReturnedInFull());
    }

    public function testAReturnStoredWithoutQuantitiesIsOfTheWholeOrder(): void
    {
        $order = self::delivered(OrderExamples::paidDelivery());
        $order->registerReturn(self::staff(), 'Zwrot', new \DateTimeImmutable(self::RETURNED_AT));

        $copy = OrderExamples::copy($order, 7, returnedQuantities: null);

        self::assertSame([self::SHOES => 2, self::CAP => 1], $copy->returnedQuantities());
        self::assertTrue($copy->isReturnedInFull());
    }

    private static function quantity(string $variantId, int $quantity): ReturnedQuantity
    {
        return new ReturnedQuantity(VariantId::fromString($variantId), $quantity);
    }

    private static function staff(): StaffActor
    {
        return StaffActor::of('kc-staff-1', 'anna');
    }

    private static function delivered(\App\Ordering\Domain\OrderDelivery $delivery): Order
    {
        $order = OrderExamples::placed(delivery: $delivery);

        return self::deliver($order, $order->totals()->gross()->amount());
    }

    private static function deliver(Order $order, int $total): Order
    {
        $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), $total, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
        $order->ship(self::staff(), null, null, new \DateTimeImmutable('2026-11-06 09:00:00+00:00'));
        $order->deliver(self::staff(), null, new \DateTimeImmutable('2026-11-07 10:00:00+00:00'));
        $order->releaseEvents();

        return $order;
    }

    /**
     * A delivered order of one line of 2 at 51,00 zł with 1,99 zł of a discount code (100,01 zł) and a free delivery.
     */
    private static function discounted(): Order
    {
        $price = PriceCopy::of(5_100, 0, 5_100, 0, 'zero', Currency::PLN);
        $contact = Contact::of(EmailAddress::fromString('jan@example.com'), 'Jan Kowalski', '600100200');
        $address = ShippingAddress::inPoland('Długa 1', '00-950', 'Warszawa');
        $order = Order::place(
            OrderId::fromString(OrderExamples::ORDER),
            OrderNumber::fromSequence(100001),
            OrderOwner::guest(),
            AccessToken::fromString(OrderExamples::TOKEN),
            $contact,
            $address,
            [OrderLine::of(VariantId::fromString(self::SHOES), ProductId::fromString('c0ffee00-7c1a-7c4e-9a6e-000000000042'), 'Buty Asfalt', '42', 2, $price, LineAmounts::of(199, 10_001, 0, 10_001, Currency::PLN), null)],
            OrderDiscount::of('MINUS199', OrderDiscountKind::Amount, 199, Money::of(199, Currency::PLN)),
            OrderExamples::freeDelivery(),
            IdempotencyKey::fromString('key-1'),
            RequestFingerprint::of('guest:cart', $contact, $address, 10_001),
            new \DateTimeImmutable(OrderExamples::PLACED_AT),
        );

        return self::deliver($order, 10_001);
    }
}
