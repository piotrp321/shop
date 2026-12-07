<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnNotRestockable;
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
    private const string NOW = '2026-11-09 10:00:00+00:00';

    public function testARestockRecordsWhoWhenAndHowManyOfEachLineWithoutChangingTheStatus(): void
    {
        $order = self::returned();
        $history = $order->history();

        $order->restockReturn(self::staff(), [self::quantity(self::SHOES, 2)], ' Czapka zniszczona ', new \DateTimeImmutable(self::NOW));

        $restock = $order->restock();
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

        $order->restockReturn(self::staff(), [self::quantity(self::SHOES, 0), self::quantity(self::CAP, 0)], '   ', new \DateTimeImmutable(self::NOW));

        self::assertNotNull($order->restock());
        self::assertSame([], $order->restock()->quantities());
        self::assertNull($order->restock()->note());
    }

    public function testEveryLineMayBeRestockedInFull(): void
    {
        $order = self::returned();

        $order->restockReturn(self::staff(), [self::quantity(self::CAP, 1), self::quantity(self::SHOES, 2)], null, new \DateTimeImmutable(self::NOW));

        self::assertSame([self::SHOES => 2, self::CAP => 1], $order->restock()?->quantities());
    }

    public function testASecondRestockIsRefused(): void
    {
        $order = self::returned();
        $order->restockReturn(self::staff(), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));

        $this->expectException(ReturnNotRestockable::class);
        $order->restockReturn(self::staff(), [self::quantity(self::CAP, 1)], null, new \DateTimeImmutable(self::NOW));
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
    public function testOnlyAReturnedOrderIsRestocked(string $state): void
    {
        $order = self::orderIn($state);

        try {
            $order->restockReturn(self::staff(), [self::quantity(self::SHOES, 1)], null, new \DateTimeImmutable(self::NOW));
            self::fail('A restock of an order that is not returned must be refused.');
        } catch (ReturnNotRestockable $e) {
            self::assertSame('tag:piotrp321.github.io,2026:shop/problems/return-not-restockable', $e->problemType());
            self::assertSame('Towar tego zamówienia nie czeka na przyjęcie na stan.', $e->getMessage());
        }
        self::assertNull($order->restock());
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
            $order->restockReturn(self::staff(), array_map(static fn (array $q): ReturnedQuantity => self::quantity($q[0], $q[1]), $quantities), null, new \DateTimeImmutable(self::NOW));
            self::fail('Wrong quantities must be refused.');
        } catch (InvalidOrderInput $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertNull($order->restock());
    }

    public function testANoteBreakingTheRulesIsRefused(): void
    {
        $order = self::returned();

        $this->expectExceptionObject(InvalidOrderInput::noteTooLong());
        $order->restockReturn(self::staff(), [], str_repeat('a', 501), new \DateTimeImmutable(self::NOW));
    }

    public function testReconstituteKeepsTheRestock(): void
    {
        $order = self::returned();
        $order->restockReturn(self::staff(), [self::quantity(self::CAP, 1)], 'Ok', new \DateTimeImmutable(self::NOW));

        $copy = OrderExamples::copy($order, 9);

        self::assertEquals($order->restock(), $copy->restock());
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
            $order->registerReturn(self::staff(), 'Zwrot towaru', new \DateTimeImmutable('2026-11-08 11:00:00+00:00'));
        }
        $order->releaseEvents();

        return $order;
    }
}
