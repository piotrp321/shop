<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\IdempotencyKey;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderReturnId;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\PaymentId;
use App\Ordering\Domain\ReturnedQuantity;
use App\Ordering\Domain\ReturnRequest;
use App\Ordering\Domain\ReturnRequestAlreadyDecided;
use App\Ordering\Domain\ReturnRequestId;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestReason;
use App\Ordering\Domain\ReturnRequestRejected;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\Domain\ReturnRequestSubmitted;
use App\Ordering\Domain\ReturnRequestWindowClosed;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\VariantId;
use App\Tests\Unit\Ordering\OrderExamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A request of a customer to return or complain about pieces of a delivered order (R1, R5 of
 * docs/features/post-sale/spec.md): the window of self-service (D3), the reason and the description by kind, the
 * pieces still free to request, and the final decision of staff.
 */
final class ReturnRequestTest extends TestCase
{
    private const string SHOES = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string CAP = '0192f0c4-7c1a-7c4e-9a6e-000000000002';
    private const string OTHER = '0192f0c4-7c1a-7c4e-9a6e-000000000099';
    /** The delivery of delivered(): 11:00 on 7 November in Europe/Warsaw. */
    private const string DELIVERED_AT = '2026-11-07 10:00:00+00:00';
    private const string NOW = '2026-11-10 12:00:00+00:00';

    public function testAWithdrawalWithoutAReasonIsSubmittedForFreePieces(): void
    {
        $request = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::CAP, 1), self::pieces(self::SHOES, 2)]);

        self::assertSame(ReturnRequestStatus::Submitted, $request->status());
        self::assertSame(1, $request->sequence());
        self::assertNull($request->reason());
        self::assertNull($request->description());
        // In the order of the lines of the order, whatever the order of the given lines.
        self::assertSame([self::SHOES => 2, self::CAP => 1], $request->quantities());
        $events = $request->pullEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(ReturnRequestSubmitted::class, $events[0]);
        self::assertSame(OrderExamples::ORDER, $events[0]->orderId);
    }

    public function testAComplaintKeepsTheLinesOfItsDescriptionTrimmed(): void
    {
        $request = self::submit(self::delivered(), [], 'complaint', 'defective', "  Nie działa.\nPo dwóch dniach.\u{00A0}", [self::pieces(self::SHOES, 1)]);

        self::assertSame(ReturnRequestReason::Defective, $request->reason());
        self::assertSame("Nie działa.\nPo dwóch dniach.", $request->description());
    }

    /**
     * @return iterable<string, array{string, ?string, ?string, string}>
     */
    public static function invalidContent(): iterable
    {
        yield 'unknown kind' => ['exchange', null, null, 'Wybierz zwrot albo reklamację.'];
        yield 'complaint without a reason' => ['complaint', null, 'Produkt nie działa.', 'Podaj powód reklamacji.'];
        yield 'reason of the other kind' => ['withdrawal', 'defective', null, 'Wybierz powód z listy.'];
        yield 'unknown reason' => ['withdrawal', 'bored', null, 'Wybierz powód z listy.'];
        yield 'complaint without a description' => ['complaint', 'damaged', null, 'Opisz problem w co najmniej 10 znakach.'];
        yield 'complaint of white space' => ['complaint', 'damaged', "\u{00A0}\u{3000}   \u{200B}", 'Opisz problem w co najmniej 10 znakach.'];
        yield 'complaint of 9 characters' => ['complaint', 'damaged', 'Zepsute!!', 'Opisz problem w co najmniej 10 znakach.'];
        yield 'tab' => ['withdrawal', null, "Za\tmałe", 'Opis zawiera niedozwolone znaki.'];
        yield 'line separator' => ['withdrawal', null, "Za\u{2028}małe", 'Opis zawiera niedozwolone znaki.'];
        yield 'carriage return' => ['withdrawal', null, "Za\r\nmałe", 'Opis zawiera niedozwolone znaki.'];
        yield 'NUL' => ['withdrawal', null, "Za\0małe", 'Opis zawiera niedozwolone znaki.'];
        yield '2001 characters' => ['withdrawal', null, str_repeat('ż', 2001), 'Opis może mieć najwyżej 2000 znaków.'];
    }

    #[DataProvider('invalidContent')]
    public function testInvalidContentIsRejected(string $kind, ?string $reason, ?string $description, string $message): void
    {
        $this->expectException(InvalidOrderInput::class);
        $this->expectExceptionMessage($message);

        self::submit(self::delivered(), [], $kind, $reason, $description, [self::pieces(self::SHOES, 1)]);
    }

    public function testAWithdrawalOfWhiteSpaceHasNoDescriptionAnd2000CharactersAreAllowed(): void
    {
        self::assertNull(self::submit(self::delivered(), [], 'withdrawal', null, " \u{00A0}\n ", [self::pieces(self::SHOES, 1)])->description());
        self::assertSame(2000, mb_strlen((string) self::submit(self::delivered(), [], 'withdrawal', null, str_repeat('ż', 2000), [self::pieces(self::SHOES, 1)])->description()));
    }

    /**
     * @return iterable<string, array{list<ReturnedQuantity>, string}>
     */
    public static function invalidPieces(): iterable
    {
        yield 'no line' => [[], 'Zgłoś co najmniej jedną sztukę.'];
        yield 'variant of another order' => [[self::pieces(self::OTHER, 1)], 'Ten wariant nie należy do zamówienia.'];
        yield 'variant twice' => [[self::pieces(self::SHOES, 1), self::pieces(self::SHOES, 1)], 'Wariant może wystąpić na liście tylko raz.'];
        yield 'zero pieces' => [[self::pieces(self::SHOES, 0)], 'Podaj liczbę sztuk od 1 do liczby sztuk, które można jeszcze zgłosić.'];
        yield 'more than ordered' => [[self::pieces(self::SHOES, 3)], 'Podaj liczbę sztuk od 1 do liczby sztuk, które można jeszcze zgłosić.'];
    }

    /**
     * @param list<ReturnedQuantity> $lines
     */
    #[DataProvider('invalidPieces')]
    public function testInvalidPiecesAreRejected(array $lines, string $message): void
    {
        $this->expectException(InvalidReturnQuantities::class);
        $this->expectExceptionMessage($message);

        self::submit(self::delivered(), [], 'withdrawal', null, null, $lines);
    }

    public function testAnOpenRequestHoldsItsPiecesAndADecidedOneFreesThemOrReturnsThem(): void
    {
        $order = self::delivered();
        $open = self::submit($order, [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);

        self::assertSame(1, ReturnRequest::freeQuantityOf($order, [$open], VariantId::fromString(self::SHOES)));
        $second = self::submit($order, [$open], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);
        self::assertSame(2, $second->sequence());
        self::assertSame(0, ReturnRequest::freeQuantityOf($order, [$open, $second], VariantId::fromString(self::SHOES)));
        try {
            self::submit($order, [$open, $second], 'complaint', 'damaged', 'Pęknięta podeszwa buta.', [self::pieces(self::SHOES, 1)]);
            self::fail('The pieces of open requests are not free.');
        } catch (InvalidReturnQuantities $e) {
            self::assertSame('quantity', $e->field);
        }

        // A rejected request frees its pieces; an accepted one makes them returned.
        $open->reject(self::staff(), 'Brak śladów wady.', new \DateTimeImmutable(self::NOW));
        self::assertSame(1, ReturnRequest::freeQuantityOf($order, [$open, $second], VariantId::fromString(self::SHOES)));
        $return = $order->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), self::staff(), 'Przyjęte zgłoszenie', new \DateTimeImmutable(self::NOW), $second->acceptedQuantities(null), $second->id()->toString());
        $second->accept(self::staff(), $return->id(), new \DateTimeImmutable(self::NOW));
        self::assertSame(1, ReturnRequest::freeQuantityOf($order, [$open, $second], VariantId::fromString(self::SHOES)));
        // After a partial return the order is still delivered, so the rest can still be requested.
        self::submit($order, [$open, $second], 'withdrawal', null, null, [self::pieces(self::SHOES, 1), self::pieces(self::CAP, 1)]);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function windows(): iterable
    {
        // Delivered on 7 November (Europe/Warsaw): a withdrawal until the end of 21 November, a complaint until the end
        // of 7 November two years later, both in Polish time.
        yield 'withdrawal, last second' => ['withdrawal', '2026-11-21 22:59:59+00:00', true];
        yield 'withdrawal, the next day' => ['withdrawal', '2026-11-21 23:00:00+00:00', false];
        yield 'complaint after 14 days' => ['complaint', '2026-11-25 08:00:00+00:00', true];
        yield 'complaint, last second' => ['complaint', '2028-11-07 22:59:59+00:00', true];
        yield 'complaint, the next day' => ['complaint', '2028-11-07 23:00:00+00:00', false];
    }

    #[DataProvider('windows')]
    public function testTheWindowOfSelfServiceEndsWithTheLastDayInPolishTime(string $kind, string $now, bool $open): void
    {
        if (!$open) {
            $this->expectException(ReturnRequestWindowClosed::class);
        }

        $request = self::submit(self::delivered(), [], $kind, 'complaint' === $kind ? 'damaged' : null, 'complaint' === $kind ? 'Pęknięta podeszwa buta.' : null, [self::pieces(self::SHOES, 1)], $now);

        self::assertSame(ReturnRequestKind::from($kind), $request->kind());
    }

    public function testAnOrderNotDeliveredOrReturnedInFullHasNoWindow(): void
    {
        $shipped = OrderExamples::placed();
        $shipped->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
        $shipped->ship(self::staff(), null, null, new \DateTimeImmutable('2026-11-06 09:00:00+00:00'));
        $returned = self::delivered();
        $returned->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), self::staff(), 'Wszystko', new \DateTimeImmutable(self::NOW));

        foreach ([$shipped, $returned] as $order) {
            try {
                self::submit($order, [], 'complaint', 'damaged', 'Pęknięta podeszwa buta.', [self::pieces(self::CAP, 1)]);
                self::fail('Only a delivered order has a window.');
            } catch (ReturnRequestWindowClosed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStaffAcceptsTheRequestedPiecesOrFewer(): void
    {
        $request = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::SHOES, 2), self::pieces(self::CAP, 1)]);

        self::assertEquals([self::pieces(self::SHOES, 2), self::pieces(self::CAP, 1)], $request->acceptedQuantities(null));
        // A line left out or with 0 keeps none; the lines stay as given, so an error of the return names the line.
        $order = self::delivered();
        $accepted = $request->acceptedQuantities([self::pieces(self::CAP, 0), self::pieces(self::SHOES, 1)]);
        self::assertEquals([self::pieces(self::CAP, 0), self::pieces(self::SHOES, 1)], $accepted);
        $return = $order->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), self::staff(), 'Przyjęte zgłoszenie', new \DateTimeImmutable(self::NOW), $accepted, $request->id()->toString());
        self::assertSame([self::SHOES => 1], $return->quantities());
    }

    public function testAReturnInThePanelTakesNoPieceOfAnOpenRequest(): void
    {
        $order = self::delivered();
        $open = self::submit($order, [], 'complaint', 'damaged', 'Pęknięta podeszwa buta.', [self::pieces(self::SHOES, 1)]);

        // Two pieces of shoes, one of them in the open request: one is free, the cap is free.
        ReturnRequest::assertNotRequested($order, [$open], [self::pieces(self::SHOES, 1), self::pieces(self::CAP, 1)]);
        foreach ([[[self::pieces(self::CAP, 1), self::pieces(self::SHOES, 2)], 1, 'quantity'], [null, null, '']] as [$lines, $index, $field]) {
            try {
                ReturnRequest::assertNotRequested($order, [$open], $lines);
                self::fail('A return takes a piece of an open request.');
            } catch (InvalidReturnQuantities $e) {
                self::assertSame([$index, $field], [$e->index, $e->field]);
            }
        }
        // More pieces than the order has are the error of the order, not of the request.
        ReturnRequest::assertNotRequested($order, [$open], [self::pieces(self::SHOES, 3)]);

        $open->reject(self::staff(), 'Brak śladów wady.', new \DateTimeImmutable(self::NOW));
        ReturnRequest::assertNotRequested($order, [$open], null);
    }

    public function testAnOpenRequestWithNothingLeftToReturnDoesNotStopTheReturnOfTheRest(): void
    {
        $order = self::delivered();
        $open = self::submit($order, [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);
        // Its pieces came back without it (the order does not know the requests).
        $order->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), self::staff(), 'Paczka wróciła', new \DateTimeImmutable(self::NOW), [self::pieces(self::SHOES, 2)]);

        ReturnRequest::assertNotRequested($order, [$open], null);
        $order->registerReturn(OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e2'), self::staff(), 'Paczka wróciła', new \DateTimeImmutable(self::NOW), null);
        // Returned in full: the order tells that it allows no return.
        ReturnRequest::assertNotRequested($order, [$open], null);
        self::assertSame(OrderStatus::Returned, $order->status());
    }

    /**
     * @return iterable<string, array{list<ReturnedQuantity>, string}>
     */
    public static function invalidAcceptances(): iterable
    {
        yield 'more than requested' => [[self::pieces(self::SHOES, 2)], 'quantity'];
        yield 'not requested' => [[self::pieces(self::CAP, 1)], 'variantId'];
        yield 'twice' => [[self::pieces(self::SHOES, 1), self::pieces(self::SHOES, 1)], 'variantId'];
        yield 'negative' => [[self::pieces(self::SHOES, -1)], 'quantity'];
        yield 'nothing' => [[self::pieces(self::SHOES, 0)], ''];
    }

    /**
     * @param list<ReturnedQuantity> $lines
     */
    #[DataProvider('invalidAcceptances')]
    public function testStaffCannotAcceptPiecesNotRequested(array $lines, string $field): void
    {
        $request = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);

        try {
            $request->acceptedQuantities($lines);
            self::fail('Not requested pieces are accepted.');
        } catch (InvalidReturnQuantities $e) {
            self::assertSame($field, $e->field);
        }
    }

    public function testTheDecisionIsFinal(): void
    {
        $accepted = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);
        $accepted->accept(self::staff(), OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e1'), new \DateTimeImmutable(self::NOW));
        $rejected = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);
        $rejected->pullEvents();
        $rejected->reject(self::staff(), '  Produkt nosi ślady używania. ', new \DateTimeImmutable(self::NOW));

        self::assertSame(ReturnRequestStatus::Accepted, $accepted->status());
        self::assertSame('0192f0c4-7c1a-7c4e-9a6e-0000000000e1', $accepted->returnId()?->toString());
        self::assertSame(ReturnRequestStatus::Rejected, $rejected->status());
        self::assertSame('Produkt nosi ślady używania.', $rejected->rejectionReason());
        self::assertSame('anna', $rejected->decidedBy()?->username());
        $events = $rejected->pullEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(ReturnRequestRejected::class, $events[0]);

        foreach ([$accepted, $rejected] as $request) {
            foreach ([
                static fn () => $request->accept(self::staff(), OrderReturnId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000e2'), new \DateTimeImmutable(self::NOW)),
                static fn () => $request->reject(self::staff(), 'Powód', new \DateTimeImmutable(self::NOW)),
            ] as $decide) {
                try {
                    $decide();
                    self::fail('A decided request is decided again.');
                } catch (ReturnRequestAlreadyDecided) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function invalidRejectionReasons(): iterable
    {
        yield 'none' => [null, 'Podaj powód odrzucenia.'];
        yield 'white space' => ["\u{00A0} \u{200B}", 'Podaj powód odrzucenia.'];
        yield 'new line' => ["Ślady\nużycia", 'Powód odrzucenia zawiera niedozwolone znaki.'];
        yield '501 characters' => [str_repeat('ą', 501), 'Powód odrzucenia może mieć najwyżej 500 znaków.'];
    }

    #[DataProvider('invalidRejectionReasons')]
    public function testARejectionHasAReasonOfOneLine(?string $reason, string $message): void
    {
        $request = self::submit(self::delivered(), [], 'withdrawal', null, null, [self::pieces(self::SHOES, 1)]);

        try {
            $request->reject(self::staff(), $reason, new \DateTimeImmutable(self::NOW));
            self::fail('An invalid reason is taken.');
        } catch (InvalidOrderInput $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame(ReturnRequestStatus::Submitted, $request->status());
    }

    public function testTheFingerprintTellsAnotherContentFromARepetition(): void
    {
        $lines = [self::pieces(self::SHOES, 1)];
        $fingerprint = ReturnRequest::fingerprintOf('withdrawal', null, 'Za małe', $lines);

        self::assertSame($fingerprint, ReturnRequest::fingerprintOf('withdrawal', null, 'Za małe', [self::pieces(self::SHOES, 1)]));
        self::assertNotSame($fingerprint, ReturnRequest::fingerprintOf('withdrawal', null, 'Za duże', $lines));
        self::assertNotSame($fingerprint, ReturnRequest::fingerprintOf('withdrawal', null, 'Za małe', [self::pieces(self::SHOES, 2)]));
        self::assertNotSame($fingerprint, ReturnRequest::fingerprintOf('withdrawal', 'wrong_size', 'Za małe', $lines));
    }

    /**
     * @param list<ReturnRequest>    $requests
     * @param list<ReturnedQuantity> $lines
     */
    private static function submit(Order $order, array $requests, string $kind, ?string $reason, ?string $description, array $lines, string $now = self::NOW): ReturnRequest
    {
        return ReturnRequest::submit(
            ReturnRequestId::fromString(\sprintf('0192f0c4-7c1a-7c4e-9a6e-%012d', 900 + \count($requests))),
            $order,
            $requests,
            $kind,
            $reason,
            $description,
            $lines,
            IdempotencyKey::fromString('request-'.\count($requests)),
            ReturnRequest::fingerprintOf($kind, $reason, $description, $lines),
            new \DateTimeImmutable($now),
        );
    }

    private static function delivered(): Order
    {
        $order = OrderExamples::placed();
        $order->markPaid(PaymentId::fromString('0192f0c4-7c1a-7c4e-9a6e-0000000000b1'), OrderExamples::TOTAL, 'PLN', new \DateTimeImmutable('2026-11-05 12:10:00+00:00'), new \DateTimeImmutable('2026-11-05 12:10:05+00:00'));
        $order->ship(self::staff(), null, null, new \DateTimeImmutable('2026-11-06 09:00:00+00:00'));
        $order->deliver(self::staff(), null, new \DateTimeImmutable(self::DELIVERED_AT));
        $order->releaseEvents();

        return $order;
    }

    private static function pieces(string $variantId, int $quantity): ReturnedQuantity
    {
        return new ReturnedQuantity(VariantId::fromString($variantId), $quantity);
    }

    private static function staff(): StaffActor
    {
        return StaffActor::of('kc-staff-1', 'anna');
    }
}
