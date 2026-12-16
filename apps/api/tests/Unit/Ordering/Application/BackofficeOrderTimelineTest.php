<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\View\BackofficeOrderTimeline;
use App\Ordering\Application\View\OrderDetailsChangeView;
use App\Ordering\Application\View\OrderNoteView;
use App\Ordering\Application\View\OrderReturnView;
use App\Ordering\Application\View\RefundView;
use App\Ordering\Application\View\ReturnRestockView;
use App\Ordering\Application\View\StatusChangeView;
use PHPUnit\Framework\TestCase;

final class BackofficeOrderTimelineTest extends TestCase
{
    public function testTheChangesAndTheNotesAreOneLineOldestFirstAChangeBeforeANoteOfTheSameMoment(): void
    {
        $placed = self::change(null, 'new', '10:00:00');
        $paid = self::change('new', 'paid', '10:05:00');
        $shipped = self::change('paid', 'shipped', '12:00:00');
        $early = self::note('a', '10:01:00');
        $atPayment = self::note('b', '10:05:00');
        $sameMomentLater = self::note('c', '10:05:00');
        $last = self::note('d', '13:00:00');

        $timeline = BackofficeOrderTimeline::of([$placed, $paid, $shipped], [$early, $atPayment, $sameMomentLater, $last]);

        self::assertSame([$placed, $early, $paid, $atPayment, $sameMomentLater, $shipped, $last], $timeline);
    }

    public function testTheHistoryKeepsItsOwnOrderEvenWhenTheClockWentBack(): void
    {
        // The positions of the history are its order; a moment of a change earlier than the one before does not move it.
        $placed = self::change(null, 'new', '10:00:00');
        $paid = self::change('new', 'paid', '09:59:59');
        $note = self::note('a', '09:59:00');

        self::assertSame([$note, $placed, $paid], BackofficeOrderTimeline::of([$placed, $paid], [$note]));
    }

    public function testAReturnGoesBeforeTheChangeItMadeAndItsRestockFollowsItAmongTheNotesByTheirMoment(): void
    {
        $placed = self::change(null, 'new', '10:00:00');
        $returned = self::change('delivered', 'returned', '12:00:00');
        $restock = self::restock('1', 2, '14:00:00');
        $return = self::return('1', 2, '12:00:00', $restock);
        $beforeRestock = self::note('a', '13:00:00');
        $atRestock = self::note('b', '14:00:00');
        $afterRestock = self::note('c', '15:00:00');

        self::assertSame(
            [$placed, $return, $returned, $beforeRestock, $restock, $atRestock, $afterRestock],
            BackofficeOrderTimeline::of([$placed, $returned], [$beforeRestock, $atRestock, $afterRestock], [$return]),
        );
    }

    public function testReturnsThatLeftTheStatusAloneAreOrderedByTheirMomentAfterTheHistoryBeforeThem(): void
    {
        $placed = self::change(null, 'new', '10:00:00');
        $delivered = self::change('shipped', 'delivered', '11:00:00');
        $first = self::return('1', 1, '12:00:00', null);
        $secondRestock = self::restock('2', 2, '13:30:00');
        $second = self::return('2', 2, '13:00:00', $secondRestock);
        $note = self::note('a', '12:30:00');

        self::assertSame(
            [$placed, $delivered, $first, $note, $second, $secondRestock],
            BackofficeOrderTimeline::of([$placed, $delivered], [$note], [$first, $second]),
        );
    }

    public function testACorrectionOfTheDetailsGoesByItsMomentBeforeAChangeOfTheSameMoment(): void
    {
        $placed = self::change(null, 'new', '10:00:00');
        $paid = self::change('new', 'paid', '12:00:00');
        $note = self::note('a', '11:00:00');
        $early = new OrderDetailsChangeView(new \DateTimeImmutable('2026-12-06 10:30:00+00:00'), 'kc-1', 'anna', []);
        $atPayment = new OrderDetailsChangeView(new \DateTimeImmutable('2026-12-06 12:00:00+00:00'), 'kc-1', 'anna', []);

        self::assertSame([$placed, $early, $note, $atPayment, $paid], BackofficeOrderTimeline::of([$placed, $paid], [$note], [], [$early, $atPayment]));
    }

    public function testAnOrderWithoutNotesHasItsHistory(): void
    {
        $placed = self::change(null, 'new', '10:00:00');

        self::assertSame([$placed], BackofficeOrderTimeline::of([$placed], []));
    }

    private static function change(?string $from, string $to, string $at): StatusChangeView
    {
        return new StatusChangeView($from, $to, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'system', null, null, null);
    }

    private static function restock(string $id, int $sequence, string $at): ReturnRestockView
    {
        return new ReturnRestockView('0192f0c4-7c1a-7c4e-9a6e-0000000000e'.$id, $sequence, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'kc-2', 'magda', null, []);
    }

    private static function return(string $id, int $sequence, string $at, ?ReturnRestockView $restock): OrderReturnView
    {
        return new OrderReturnView('0192f0c4-7c1a-7c4e-9a6e-0000000000e'.$id, $sequence, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'kc-1', 'anna', 'Zwrot', [], new RefundView(100, 'PLN', new \DateTimeImmutable('2026-12-20 12:00:00+00:00'), false, null, null, null, null), $restock, null);
    }

    private static function note(string $text, string $at): OrderNoteView
    {
        return new OrderNoteView('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d0'.$text, $text, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'kc-1', 'anna');
    }
}
