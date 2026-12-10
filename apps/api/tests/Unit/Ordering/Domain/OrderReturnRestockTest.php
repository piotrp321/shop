<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnNotRestockable;
use App\Ordering\Domain\ReturnRestock;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The goods of a returned order put back on the stock (P4 of docs/features/order-management/spec.md): once, for the
 * lines of the order only, 0 to the returned pieces of the line, without a change of the status, the history or an event.
 */
final class OrderReturnRestockTest extends TestCase
{
    private const string SHOES = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string CAP = '0192f0c4-7c1a-7c4e-9a6e-000000000002';
    private const string RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e1';
    private const string OTHER_RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000e2';
    private const string NOW = '2026-11-09 10:00:00+00:00';

    public function testARestockRecordsWhoWhenAndHowManyOfEachLineWithoutChangingTheStatus(): void
    {
        $order = self::returned();
        $history = $order->history();

        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 2)], ' Czapka zniszczona ', new \DateTimeImmutable(self::NOW));

        $restock = self::restockOf($order);
        self::assertNotNull($restock);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $restock->restockedAt());
        self::assertSame(['kc-staff-1', 'anna'], [$restock->staff()->staffId(), $restock->staff()->username()]);
        self::assertSame('Czapka zniszczona', $restock->note());
        self::assertSame([self::SHOES => 2], $restock->quantities());
        self::assertSame(2, $restock->quantityOf(VariantId::fromString(self::SHOES)));
        self::assertSame(0, $restock->quantityOf(VariantId::fromString(self::CAP)));
        self::assertSame('returned', $order->status()->value);
        self::assertSame($history, $order->history());
        self::assertSame([], $order->releaseEvents());
    }

    public function testARestockOfNothingClosesTheReturnWithoutANote(): void
    {
        $order = self::returned();

        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 0), self::quantity(self::CAP, 0)], '   ', new \DateTimeImmutable(self::NOW));

        $restock = self::restockOf($order);
        self::assertNotNull($restock);
        self::assertSame([], $restock->quantities());
        self::assertNull($restock->note());
    }

    public function testEveryLineMayBeRestockedInFull(): void
    {
        $order = self::returned();

        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::CAP, 1), self::quantity(self::SHOES, 2)], null, new \DateTimeImmutable(self::NOW));

        self::assertSame([self::SHOES => 2, self::CAP => 1], self::restockOf($order)?->quantities());
    }

    public function testASecondRestockIsRefused(): void
    {
        $order = self::returned();
        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));

        $this->expectException(ReturnNotRestockable::class);
        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::CAP, 1)], null, new \DateTimeImmutable(self::NOW));
    }

    public function testEachReturnOfAnOrderIsRestockedOnItsOwnWithinItsOwnPieces(): void
    {
        $order = self::orderIn('delivered');
        $order->registerReturn(self::returnId(), self::staff(), 'Pierwszy zwrot', new \DateTimeImmutable('2026-11-08 11:00:00+00:00'), [self::quantity(self::SHOES, 1)]);
        $order->registerReturn(OrderReturnId::fromString(self::OTHER_RETURN), self::staff(), 'Drugi zwrot', new \DateTimeImmutable('2026-11-09 11:00:00+00:00'));

        try {
            $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 2)], null, new \DateTimeImmutable(self::NOW));
            self::fail('A restock of more pieces than the return took must be refused.');
        } catch (InvalidOrderInput $e) {
            self::assertSame('Podaj liczbę sztuk od 0 do zwróconej ilości.', $e->getMessage());
        }
        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));

        self::assertSame([self::SHOES => 1], self::restockOf($order)?->quantities());
        self::assertNull($order->returnOf(OrderReturnId::fromString(self::OTHER_RETURN))?->restock());
        $order->restockReturn(self::staff(), OrderReturnId::fromString(self::OTHER_RETURN), [self::quantity(self::SHOES, 1), self::quantity(self::CAP, 1)], null, new \DateTimeImmutable(self::NOW));
        $restock = self::restockOf($order, self::OTHER_RETURN);
        self::assertNotNull($restock);
        self::assertSame([self::SHOES => 1, self::CAP => 1], $restock->quantities());
    }

    public function testAReturnOfAnotherIdIsRefused(): void
    {
        $order = self::returned();

        $this->expectException(ReturnNotRestockable::class);
        $order->restockReturn(self::staff(), OrderReturnId::fromString(self::OTHER_RETURN), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notReturned(): iterable
    {
        foreach (['new', 'paid', 'shipped', 'delivered', 'cancelled'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('notReturned')]
    public function testAnOrderWithoutAReturnIsNotRestocked(string $state): void
    {
        $order = self::orderIn($state);

        try {
            $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));
            self::fail('A restock of an order that is not returned must be refused.');
        } catch (ReturnNotRestockable $e) {
            self::assertSame('tag:piotrp321.github.io,2026:shop/problems/return-not-restockable', $e->problemType());
            self::assertSame('Towar tego zamówienia nie czeka na przyjęcie na stan.', $e->getMessage());
        }
        self::assertNull(self::restockOf($order));
    }

    /**
     * @return iterable<string, array{list<array{string, int}>, string}>
     */
    public static function wrongQuantities(): iterable
    {
        $range = 'Podaj liczbę sztuk od 0 do zwróconej ilości.';
        yield 'more than the line' => [[[self::SHOES, 3]], $range];
        yield 'below zero' => [[[self::CAP, -1]], $range];
        yield 'a variant of no line' => [[['0192f0c4-7c1a-7c4e-9a6e-000000000099', 1]], 'Ten wariant nie należy do zamówienia.'];
        yield 'a variant twice' => [[[self::SHOES, 1], [self::SHOES, 1]], 'Ten wariant nie należy do zamówienia.'];
    }

    /**
     * @param list<array{string, int}> $quantities
     */
    #[DataProvider('wrongQuantities')]
    public function testQuantitiesOutsideTheLinesAreRefused(array $quantities, string $message): void
    {
        $order = self::returned();

        try {
            $order->restockReturn(self::staff(), self::returnId(), array_map(static fn (array $q): ReturnedQuantity => self::quantity($q[0], $q[1]), $quantities), null, new \DateTimeImmutable(self::NOW));
            self::fail('Wrong quantities must be refused.');
        } catch (InvalidOrderInput $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertNull(self::restockOf($order));
    }

    public function testANoteBreakingTheRulesIsRefused(): void
    {
        $order = self::returned();

        $this->expectExceptionObject(InvalidOrderInput::noteTooLong());
        $order->restockReturn(self::staff(), self::returnId(), [], str_repeat('a', 501), new \DateTimeImmutable(self::NOW));
    }

    public function testReconstituteKeepsTheRestock(): void
    {
        $order = self::returned();
        $order->restockReturn(self::staff(), self::returnId(), [self::quantity(self::CAP, 1)], 'Ok', new \DateTimeImmutable(self::NOW));

        $copy = OrderExamples::copy($order, 9);

        self::assertEquals(self::restockOf($order), self::restockOf($copy));
    }

    private static function returnId(): OrderReturnId
    {
        return OrderReturnId::fromString(self::RETURN);
    }

    private static function restockOf(Order $order, ?string $returnId = null): ?ReturnRestock
    {
        return $order->returnOf(null === $returnId ? self::returnId() : OrderReturnId::fromString($returnId))?->restock();
    }

    private static function quantity(string $variantId, int $quantity): ReturnedQuantity
    {
        return new ReturnedQuantity(VariantId::fromString($variantId), $quantity);
    }

    private static function staff(): StaffActor
    {
        return StaffActor::of('kc-staff-1', 'anna');
    }

    private static function returned(): Order
    {
        return self::orderIn('returned');
    }

    private static function orderIn(string $state): Order
    {
        $order = OrderExamples::placed();
        if ('new' === $state) {
            return $order;
        }
        $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
        if ('cancelled' === $state) {
            $order->cancel(self::staff(), 'Klient zrezygnował', new \DateTimeImmutable('2026-11-06 09:00:00+00:00'));
        }
        if (\in_array($state, ['shipped', 'delivered', 'returned'], true)) {
            $order->ship(self::staff(), null, null, new \DateTimeImmutable('2026-11-06 09:00:00+00:00'));
        }
        if (\in_array($state, ['delivered', 'returned'], true)) {
            $order->deliver(self::staff(), null, new \DateTimeImmutable('2026-11-07 10:00:00+00:00'));
        }
        if ('returned' === $state) {
            $order->registerReturn(self::returnId(), self::staff(), 'Zwrot towaru', new \DateTimeImmutable('2026-11-08 11:00:00+00:00'));
        }
        $order->releaseEvents();

        return $order;
    }
}
