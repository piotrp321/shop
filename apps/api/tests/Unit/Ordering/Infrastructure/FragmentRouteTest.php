<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Infrastructure;

use App\Ordering\Infrastructure\Persistence\Doctrine\FragmentRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which GIN index gives the candidates of a fragment of the search of the orders and of the customers: the bigrams for a
 * fragment from which pg_trgm extracts no trigram at all (`#!#`, `---`, `a--`, `1..`: the pattern `%fragment%` is then
 * answered by a scan of the whole trigram index), the trigrams for any other, also for a fragment that has only a
 * trigram of a padded short word (`a.b`, `ab-cd`, `@wp.pl`, `R-12`), as before the bigrams.
 *
 * A word of the pattern gives a trigram when its characters plus the padding pg_trgm adds (two spaces before it unless
 * it starts the pattern, which follows a `%`, one after it unless it ends the pattern) are at least three; the letters
 * and digits of a word are those of the database (letters, decimal digits and letter numbers: `Ⅷ` is one, `²` is not).
 */
final class FragmentRouteTest extends TestCase
{
    /**
     * @return iterable<string, array{string, FragmentRoute}>
     */
    public static function fragments(): iterable
    {
        yield 'punctuation only' => ['#!#', FragmentRoute::Bigrams];
        yield 'dashes' => ['---', FragmentRoute::Bigrams];
        yield 'dots' => ['...', FragmentRoute::Bigrams];
        yield 'an at between dots' => ['.@.', FragmentRoute::Bigrams];
        yield 'characters of the pattern only' => ['%%%', FragmentRoute::Bigrams];
        yield 'underscores only' => ['___', FragmentRoute::Bigrams];
        yield 'a space between dashes' => ['- -', FragmentRoute::Bigrams];
        yield 'a superscript digit is no digit of the index' => ['²²²', FragmentRoute::Bigrams];
        yield 'a letter at the start, nothing after it but punctuation' => ['a--', FragmentRoute::Bigrams];
        yield 'a digit at the start, nothing after it but punctuation' => ['1..', FragmentRoute::Bigrams];
        yield 'a short word at the start, then punctuation' => ['x.@', FragmentRoute::Bigrams];
        yield 'a roman numeral at the start, then punctuation' => ['Ⅷ.-', FragmentRoute::Bigrams];
        yield 'two letters around a dot (the trigram of the padded end)' => ['a.b', FragmentRoute::Trigrams];
        yield 'two words of two letters' => ['ab-cd', FragmentRoute::Trigrams];
        yield 'a part of an email, a domain' => ['@wp.pl', FragmentRoute::Trigrams];
        yield 'a part of a number' => ['R-12', FragmentRoute::Trigrams];
        yield 'a letter after dashes' => ['--a', FragmentRoute::Trigrams];
        yield 'a letter between dashes' => ['-a-', FragmentRoute::Trigrams];
        yield 'two letters at the start, then a dash' => ['ab-', FragmentRoute::Trigrams];
        yield 'two letters after a dash' => ['-ab', FragmentRoute::Trigrams];
        yield 'a roman numeral between dots' => ['.Ⅷ.', FragmentRoute::Trigrams];
        yield 'a space between short words' => ['a b', FragmentRoute::Trigrams];
        yield 'polish letters' => ['ąęś', FragmentRoute::Trigrams];
        yield 'polish capitals' => ['ĄĘŚ', FragmentRoute::Trigrams];
        yield 'a surname' => ['kowal', FragmentRoute::Trigrams];
        yield 'digits' => ['100', FragmentRoute::Trigrams];
        yield 'a part of an email' => ['jan@gm', FragmentRoute::Trigrams];
        yield 'a full email' => ['anna.nowak@example.com', FragmentRoute::Trigrams];
        yield 'not UTF-8 stays as it was' => ["\xFF\xFE\xFD", FragmentRoute::Trigrams];
    }

    #[DataProvider('fragments')]
    public function testTheRouteIsTheBigramsOnlyForAFragmentFromWhichPgTrgmExtractsNoTrigram(string $fragment, FragmentRoute $expected): void
    {
        self::assertSame($expected, FragmentRoute::of($fragment));
    }

    public function testTheTrigramRouteIsTheConditionThatIsThereTodayAndBindsOnlyThePattern(): void
    {
        $route = FragmentRoute::Trigrams;

        self::assertSame("lower(c.email) LIKE '%' || lower(:fragment) || '%'", $route->contains('lower(c.email)'));
        self::assertSame(['fragment' => 'kowal'], $route->parameters('kowal'));
    }

    public function testTheBigramRouteNarrowsTheCandidatesByTheIndexAndKeepsTheExactConditionOutOfTheTrigramIndex(): void
    {
        $sql = FragmentRoute::Bigrams->contains('lower(c.email)');

        self::assertStringContainsString('ordering_text_bigrams(lower(c.email)) @> ordering_text_bigrams(lower(CAST(:fragment_text AS text)))', $sql);
        // The exact condition is still checked on the candidates, on an expression no trigram index matches.
        self::assertStringContainsString("(lower(c.email) || '') LIKE '%' || lower(:fragment) || '%'", $sql);
        self::assertStringNotContainsString(' lower(c.email) LIKE', $sql);
    }

    public function testTheBigramsAreOfTheFragmentAsTypedAndThePatternIsEscaped(): void
    {
        self::assertSame(
            ['fragment' => 'a\\%\\_\\\\', 'fragment_text' => 'a%_\\'],
            FragmentRoute::Bigrams->parameters('a%_\\'),
        );
        self::assertSame(['fragment' => 'a\\%\\_\\\\'], FragmentRoute::Trigrams->parameters('a%_\\'));
    }
}
