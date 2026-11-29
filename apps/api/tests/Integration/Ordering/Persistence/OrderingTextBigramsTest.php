<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The function ordering_text_bigrams(text) of the migration: the distinct two-character substrings of the text as it
 * is (the callers lower it), IMMUTABLE so an index can hold its results. The module Ordering has its own: it does not
 * use the function of the module Catalog.
 */
final class OrderingTextBigramsTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'a word' => ['kowal', ['ko', 'ow', 'wa', 'al']];
        yield 'punctuation' => ['#!#', ['#!', '!#']];
        yield 'a repeated pair is there once' => ['---', ['--']];
        yield 'a dot between letters' => ['a.b', ['a.', '.b']];
        yield 'dashes in a word' => ['ab-cd', ['ab', 'b-', '-c', 'cd']];
        yield 'polish letters' => ['ąęś', ['ąę', 'ęś']];
        yield 'a unit separator' => ["a\u{1f}b", ["a\u{1f}", "\u{1f}b"]];
        yield 'one character' => ['a', []];
        yield 'nothing' => ['', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testItReturnsTheDistinctPairsOfCharacters(string $text, array $expected): void
    {
        $bigrams = $this->connection->fetchOne('SELECT array_to_json(ordering_text_bigrams(:text))', ['text' => $text]);
        self::assertIsString($bigrams);
        $actual = json_decode($bigrams, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($actual);

        sort($actual);
        sort($expected);
        self::assertSame($expected, $actual);
    }

    public function testAFragmentIsContainedInATextExactlyWhenItsPairsAre(): void
    {
        self::assertTrue($this->connection->fetchOne("SELECT ordering_text_bigrams('anna.nowak@example.com') @> ordering_text_bigrams('a.n')"));
        self::assertFalse($this->connection->fetchOne("SELECT ordering_text_bigrams('anna.nowak@example.com') @> ordering_text_bigrams('a-n')"));
    }

    public function testTheFunctionIsImmutableAndSafeInParallelSoAnIndexCanHoldIt(): void
    {
        $row = $this->connection->fetchAssociative("SELECT provolatile, proparallel, proisstrict FROM pg_proc WHERE proname = 'ordering_text_bigrams'");

        self::assertSame(['provolatile' => 'i', 'proparallel' => 's', 'proisstrict' => true], $row);
    }
}
