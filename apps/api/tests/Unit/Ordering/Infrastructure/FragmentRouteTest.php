<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Infrastructure;

use App\Ordering\Infrastructure\Persistence\Doctrine\FragmentRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which GIN index gives the candidates of a fragment of the search of the orders and of the customers: the trigrams
 * for a fragment with a word of three letters or digits (pg_trgm has a selective trigram of it, as today), the
 * bigrams for any other (`#!#`, `---`, `a.b`, `ab-cd`), from which pg_trgm extracts no trigram or only a non-selective
 * one.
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
        yield 'two letters around a dot' => ['a.b', FragmentRoute::Bigrams];
        yield 'two words of two letters' => ['ab-cd', FragmentRoute::Bigrams];
        yield 'an e-mail without a word of three characters' => ['a@b.c', FragmentRoute::Bigrams];
        yield 'a space between short words' => ['ab cd', FragmentRoute::Bigrams];
        yield 'an underscore is no letter' => ['a_b_c', FragmentRoute::Bigrams];
        yield 'polish letters' => ['ąęś', FragmentRoute::Trigrams];
        yield 'polish capitals' => ['ĄĘŚ', FragmentRoute::Trigrams];
        yield 'a surname' => ['kowal', FragmentRoute::Trigrams];
        yield 'digits' => ['100', FragmentRoute::Trigrams];
        yield 'a part of a number' => ['R-1000', FragmentRoute::Trigrams];
        yield 'a word after punctuation' => ['--abc', FragmentRoute::Trigrams];
        yield 'a part of an e-mail' => ['jan@gm', FragmentRoute::Trigrams];
        yield 'a full e-mail' => ['anna.nowak@example.com', FragmentRoute::Trigrams];
    }

    #[DataProvider('fragments')]
    public function testTheRouteIsTheBigramsOnlyForAFragmentWithoutAWordOfThreeCharacters(string $fragment, FragmentRoute $expected): void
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
