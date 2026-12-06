<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\View\BackofficeOrderTimeline;
use App\Ordering\Application\View\OrderNoteView;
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

    public function testAnOrderWithoutNotesHasItsHistory(): void
    {
        $placed = self::change(null, 'new', '10:00:00');

        self::assertSame([$placed], BackofficeOrderTimeline::of([$placed], []));
    }

    private static function change(?string $from, string $to, string $at): StatusChangeView
    {
        return new StatusChangeView($from, $to, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'system', null, null, null);
    }

    private static function note(string $text, string $at): OrderNoteView
    {
        return new OrderNoteView('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d0'.$text, $text, new \DateTimeImmutable('2026-12-06 '.$at.'+00:00'), 'kc-1', 'anna');
    }
}
