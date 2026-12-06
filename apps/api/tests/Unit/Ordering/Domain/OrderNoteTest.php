<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Domain;

use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderNote;
use App\Ordering\Domain\OrderNoteLimitReached;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderNoteTest extends TestCase
{
    private const string ORDER = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d01';
    private const string NOTE = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5d02';

    public function testANoteKeepsItsLinesAndLosesTheWhiteSpaceOfItsEnds(): void
    {
        $now = new \DateTimeImmutable('2026-12-06 10:00:00+00:00');

        $note = self::write(" \u{A0}Klient dzwonił.\r\n\tProsi o dostawę po 16.\n\u{200B}", notes: 3, now: $now);

        self::assertSame("Klient dzwonił.\r\n\tProsi o dostawę po 16.", $note->text);
        self::assertSame(self::ORDER, $note->orderId->toString());
        self::assertSame(['kc-1', 'anna'], [$note->staffId, $note->staffUsername]);
        self::assertSame($now, $note->createdAt);
        self::assertSame(self::NOTE, $note->id);
    }

    public function testTheLongestNoteHas2000CharactersOnceTrimmed(): void
    {
        self::assertSame(2000, mb_strlen(self::write(' '.str_repeat('ż', 2000).' ')->text));

        $this->expectExceptionObject(new InvalidOrderInput('Notatka może mieć najwyżej 2000 znaków.'));
        self::write(str_repeat('ż', 2001));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => ['', 'Notatka jest wymagana.'];
        yield 'only white space and invisible characters' => [" \n\t\u{A0}\u{200B}", 'Notatka jest wymagana.'];
        yield 'NUL' => ["a\0b", 'Notatka zawiera niedozwolone znaki.'];
        yield 'a line separator' => ["a\u{2028}b", 'Notatka zawiera niedozwolone znaki.'];
        yield 'a C1 control character' => ["a\u{9F}b", 'Notatka zawiera niedozwolone znaki.'];
        yield 'not UTF-8' => ["a\xC3", 'Notatka zawiera niedozwolone znaki.'];
    }

    #[DataProvider('refused')]
    public function testATextBreakingTheRuleOfTextsIsRefused(string $text, string $message): void
    {
        $this->expectExceptionObject(new InvalidOrderInput($message));

        self::write($text);
    }

    public function testAnOrderTakes500NotesAndNoMore(): void
    {
        self::write('Ostatnia', notes: 499);

        $this->expectException(OrderNoteLimitReached::class);
        $this->expectExceptionMessage('Zamówienie ma już 500 notatek, więcej nie można dodać.');
        self::write('Jedna za dużo', notes: 500);
    }

    private static function write(string $text, int $notes = 0, ?\DateTimeImmutable $now = null): OrderNote
    {
        return OrderNote::write(self::NOTE, OrderId::fromString(self::ORDER), $text, 'kc-1', 'anna', $notes, $now ?? new \DateTimeImmutable());
    }
}
