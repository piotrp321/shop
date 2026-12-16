<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use Doctrine\DBAL\Connection;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The fields of the admin list against PostgreSQL on a corpus of names (docs/features/admin-queries/spec.md, D11, D15):
 * the order `name_order, id` is the order `ORDER BY name, id`, the `lowercase` of Elasticsearch is `lower()`, and
 * `match_phrase` on `name.ng` finds the products that `name ILIKE '%phrase%'` finds, for phrases of two characters and
 * longer. A change of the glibc of the database image, of the ICU of PHP or of the analysis of the index breaks this
 * test, not the list in production.
 *
 * The order is the same only for names without the characters of {@see DIVERGENT_CHARACTERS}: glibc ignores them at the
 * first levels of the comparison (like a space), ICU `und-u-ka-shifted` counts them as letters or orders them among
 * the punctuation marks differently. Both lists are pinned here, so a change of either library shows up as a failure of
 * the test of the list that moved.
 */
final class SharedIndexCorpusTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    /** The phrases of one `_msearch`. */
    private const int PHRASES_PER_REQUEST = 100;

    /** The characters whose names are ordered as in PostgreSQL (measured with the glibc and the ICU of the images). */
    private const string SAFE_CHARACTERS = ' !"#$%&\'()*,-./:;?@[\\]_';

    /**
     * The characters that put a name elsewhere than PostgreSQL does: `+ < = > ^ ` { | } ~`, the signs and the typographic
     * punctuation (degree, copyright, registered, section, pilcrow, bullet, dashes, ellipsis, guillemets, multiplication
     * and division signs, the dot above), the zero width space, the no-break space, the emoji and the arrows and stars.
     *
     * @var list<string>
     */
    private const array DIVERGENT_CHARACTERS = [
        '+', '<', '=', '>', '^', '`', '{', '|', '}', '~',
        "\u{B0}", "\u{A9}", "\u{AE}", "\u{A7}", "\u{B6}", "\u{2022}", "\u{2013}", "\u{2014}", "\u{2026}", "\u{AB}", "\u{BB}", "\u{D7}", "\u{F7}", "\u{2D9}",
        "\u{200B}", "\u{A0}", "\u{1F600}", "\u{2605}", "\u{2192}",
    ];

    private Connection $connection;
    /** @var array<string, string> the name of every id of the corpus */
    private array $ids = [];

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        // The same types and the same collation as the column catalog_product.name, without the rest of the product.
        $this->connection->executeStatement('DROP TABLE IF EXISTS pg_temp.corpus');
        $this->connection->executeStatement('CREATE TEMPORARY TABLE corpus AS SELECT id, name FROM catalog_product WITH NO DATA');
        $this->maintenance()->setup();
    }

    /**
     * The names in the table and in the index, one product each.
     *
     * @param list<string> $names
     *
     * @return list<string> the ids, in the order of the names
     */
    private function load(array $names): array
    {
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        $ids = [];
        foreach ($names as $position => $name) {
            $id = \sprintf('00000000-0000-4000-8000-%012x', \count($this->ids) + 1);
            $this->ids[$id] = $name;
            $ids[] = $id;
            $this->connection->executeStatement('INSERT INTO corpus (id, name) VALUES (?, ?)', [$id, $name]);
            $indexer->index(new ProductDocument($id, 1, $name, crc32($id), '', 'c', 'c', ['c'], ['c'], null, [], [], null, ProductStatus::Published));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        return $ids;
    }

    /**
     * The ids of the given products in the order of `name, id` of PostgreSQL and in the order of `name_order, id` of the index.
     *
     * @param list<string> $ids
     * @param 'asc'|'desc' $direction
     *
     * @return array{list<string>, list<string>}
     */
    private function orders(array $ids, string $direction = 'asc'): array
    {
        $sql = 'SELECT id FROM corpus WHERE id = ANY(CAST(? AS uuid[])) ORDER BY name '.strtoupper($direction).', id '.strtoupper($direction);
        $postgres = $this->connection->fetchFirstColumn($sql, ['{'.implode(',', $ids).'}']);

        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            'size' => 1000,
            '_source' => false,
            'query' => ['terms' => ['id' => $ids]],
            'sort' => [['name_order' => $direction], ['id' => $direction]],
        ]]);
        \assert($response instanceof Elasticsearch);
        $hits = self::esValue($response->asArray(), 'hits', 'hits');
        \assert(\is_array($hits));
        $index = array_values(array_map(static fn (mixed $hit): string => \is_array($hit) && \is_string($hit['_id'] ?? null) ? $hit['_id'] : '', $hits));

        return [array_map(static fn (mixed $id): string => \is_string($id) ? $id : '', $postgres), $index];
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS pg_temp.corpus');
        parent::tearDown();
    }

    public function testTheOrderOfTheSortKeyAndTheIdIsTheOrderOfTheNameAndTheIdInPostgreSql(): void
    {
        $names = array_values(array_filter(self::corpus(), static fn (string $name): bool => !self::hasADivergentCharacter($name)));
        self::assertGreaterThan(150, \count($names));
        $ids = $this->load($names);

        foreach (['asc', 'desc'] as $direction) {
            [$postgres, $index] = $this->orders($ids, $direction);

            self::assertCount(\count($names), $index);
            self::assertSame($this->names($postgres), $this->names($index), \sprintf('The order of name_order, id (%s) differs from ORDER BY name, id.', $direction));
        }
    }

    public function testTheOrderIsThatOfPostgreSqlForNamesWithEveryCharacterThatIsSafe(): void
    {
        $groups = [];
        foreach (mb_str_split(self::SAFE_CHARACTERS) as $character) {
            $groups[$character] = $this->load(self::groupOf($character));
        }

        foreach ($groups as $character => $ids) {
            [$postgres, $index] = $this->orders($ids);
            self::assertSame($this->names($postgres), $this->names($index), \sprintf('The order of the names with %s differs from PostgreSQL.', json_encode((string) $character, \JSON_UNESCAPED_UNICODE)));
        }
    }

    public function testTheCharactersOfTheKnownDivergenceStillOrderTheNamesAsTheyDid(): void
    {
        // A pinned limit of D11, not a wish: when the glibc of the database image or the ICU of PHP changes and a
        // character agrees with PostgreSQL now, this test fails and the list of the divergent characters is shortened.
        $groups = [];
        foreach (self::DIVERGENT_CHARACTERS as $character) {
            $groups[$character] = $this->load(self::groupOf($character));
        }

        $agreeing = [];
        foreach ($groups as $character => $ids) {
            [$postgres, $index] = $this->orders($ids);
            if ($postgres === $index) {
                $agreeing[] = $character;
            }
        }

        self::assertSame([], $agreeing, 'These characters now give the order of PostgreSQL: remove them from DIVERGENT_CHARACTERS.');
    }

    public function testTheLowerCaseOfElasticsearchIsTheLowerOfPostgreSql(): void
    {
        $this->load(self::corpus());
        $differences = [];
        foreach ($this->connection->fetchAllKeyValue('SELECT name, lower(name) FROM corpus') as $name => $lower) {
            $name = (string) $name;
            $response = self::esClient()->indices()->analyze(['index' => $this->alias(), 'body' => ['tokenizer' => 'keyword', 'filter' => ['lowercase'], 'text' => $name]]);
            \assert($response instanceof Elasticsearch);
            $token = self::esValue($response->asArray(), 'tokens', 0, 'token');
            if ($token !== $lower) {
                $differences[] = [$name, $lower, $token];
            }
        }

        self::assertSame([], $differences);
    }

    public function testTheCharacterByCharacterLowerCaseKeepsTheLengthOfEveryName(): void
    {
        // The grams of the field are cut from the name before the filter, so the phrase and the name must be lowered
        // character by character: a character that grows or shrinks when lowered would shift the grams.
        foreach (self::corpus() as $name) {
            $lower = $this->connection->fetchOne('SELECT lower(?::text)', [$name]);
            self::assertIsString($lower);
            self::assertSame(mb_strlen($name), mb_strlen($lower), $name);
        }
    }

    public function testAPhraseOfTheNgramFieldFindsTheNamesThatILikeFinds(): void
    {
        $this->load(self::corpus());
        $phrases = $this->phrases();
        self::assertGreaterThan(500, \count($phrases));

        $differences = [];
        foreach (array_chunk($phrases, self::PHRASES_PER_REQUEST) as $chunk) {
            $body = [];
            foreach ($chunk as $phrase) {
                $body[] = new \stdClass();
                $body[] = ['size' => 1000, '_source' => false, 'query' => ['match_phrase' => ['name.ng' => ['query' => $phrase]]]];
            }
            $response = self::esClient()->msearch(['index' => $this->alias(), 'body' => $body]);
            \assert($response instanceof Elasticsearch);
            $responses = $response->asArray()['responses'] ?? null;
            \assert(\is_array($responses));
            foreach ($chunk as $position => $phrase) {
                $part = $responses[$position];
                \assert(\is_array($part));
                self::assertArrayNotHasKey('error', $part, \sprintf('Phrase %s', json_encode($phrase, \JSON_UNESCAPED_UNICODE)));
                $hits = self::esValue($part, 'hits', 'hits');
                \assert(\is_array($hits));
                $actual = array_map(static fn (mixed $hit): string => \is_array($hit) && \is_string($hit['_id']) ? $hit['_id'] : '', $hits);
                sort($actual);

                $expected = array_map(
                    static fn (mixed $id): string => \is_string($id) ? $id : '',
                    $this->connection->fetchFirstColumn(
                        'SELECT id FROM corpus WHERE name ILIKE ? ORDER BY id',
                        ['%'.strtr($phrase, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%'],
                    ),
                );
                if ($expected !== $actual) {
                    $differences[] = [
                        'phrase' => $phrase,
                        'only in ILIKE' => $this->names(array_values(array_diff($expected, $actual))),
                        'only in the index' => $this->names(array_values(array_diff($actual, $expected))),
                    ];
                }
            }
        }

        self::assertSame([], \array_slice($differences, 0, 5), \sprintf('%d of %d phrases differ from ILIKE.', \count($differences), \count($phrases)));
    }

    /**
     * Every distinct phrase of two and three characters of every name, in the case of the name and in capitals, the
     * phrases with the characters a pattern treats specially, and longer phrases up to the whole name.
     *
     * @return list<string>
     */
    private function phrases(): array
    {
        $phrases = [
            '%', 'a%', '%b', 'a%b', '_', 'a_', '_b', 'a_b', '\\', 'a\\', '\\b', 'a\\b', '\\%', '\\_', '%_', '*', 'a*', '*b', 'a*b', '?', 'a?', '?b', 'a?b',
            '.*', '.?', '[a]', 'a b', 'a  b', ' a', 'a ', ' ', '  ', 'a-b', 'a.b', 'a,b', 'a/b', '(a)', '#a', '@a', '$a', '"a', "'a", 'a:b', 'a+b', 'a&b', 'a|b', 'a~b',
            '--', '..', '__', '%%', '**', '??', '\\\\', '~', '^a', 'a$', 'AB', 'ab', 'Ab', 'aB',
        ];
        foreach (self::corpus() as $name) {
            $characters = mb_str_split($name);
            $length = \count($characters);
            for ($size = 2; $size <= min($length, 8); ++$size) {
                for ($start = 0; $start + $size <= $length; ++$start) {
                    $phrase = implode('', \array_slice($characters, $start, $size));
                    // The longer phrases are sampled: they only repeat what the grams of two and three characters did.
                    if ($size <= 3 || 0 === ($start + $size) % 3) {
                        $phrases[] = $phrase;
                        $phrases[] = mb_strtoupper($phrase);
                    }
                }
            }
            $phrases[] = $name;
        }

        return array_values(array_unique(array_filter($phrases, static fn (string $phrase): bool => mb_strlen($phrase) >= 2)));
    }

    private static function hasADivergentCharacter(string $name): bool
    {
        foreach (self::DIVERGENT_CHARACTERS as $character) {
            if (str_contains($name, $character)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Names around one character: inside a word, in front of it, behind it, doubled, with spaces, hyphens and digits.
     *
     * @return list<string>
     */
    private static function groupOf(string $character): array
    {
        return [
            'a'.$character.'b', 'ab', 'a b', 'a-b', 'a.b', 'a_b', 'A1', 'a1', 'a2', $character.'a', 'a'.$character, 'Ab'.$character,
            'b'.$character.'a', $character.$character, 'Zeta', 'zeta'.$character, 'Å'.$character,
        ];
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<string> the names of the ids, in the order of the ids
     */
    private function names(array $ids): array
    {
        return array_map(fn (mixed $id): string => \is_string($id) ? ($this->ids[$id] ?? 'unknown id '.$id) : 'not an id', $ids);
    }

    /**
     * The names: Polish characters and capitals, names equal after lower(), digits, punctuation and spaces, the characters
     * of a pattern, ligatures, characters that change when lowered, emoji, CJK, and the same name twice.
     *
     * @return list<string>
     */
    private static function corpus(): array
    {
        return [
            // Polish characters and capitals.
            'Żółć', 'zażółć', 'Zażółć gęślą jaźń', 'ĄĘ', 'ąę', 'Ąę Ćń Śś', 'Łódź', 'łódź', 'ŁÓDŹ', 'łóDŹ turystyka', 'Ćma', 'ćma', 'Śnieg', 'śnieg',
            'Źdźbło', 'źdźbło', 'Ńk', 'Ó', 'ó', 'ó2', 'Zebra', 'zebra', 'Żabka', 'zabka', 'Zabka', 'Ząbek', 'zabek', 'Zbyszek', 'ĆĆ', 'cć', 'cc',
            // Names equal after lower(), and a name twice.
            'Kurtka', 'kurtka', 'KURTKA', 'KuRtKa', 'Kurtka', 'Termos stalowy', 'TERMOS STALOWY', 'termos stalowy',
            // Digits.
            '1', '10', '2', '20', '007', '7', 'a1', 'a10', 'a2', 'A1', 'Namiot 2 osobowy', 'Namiot 10 osobowy', 'Namiot 2', 'Buty 42', 'Buty 4', 'Buty 41,5', '100% bawełna',
            // Punctuation, spaces and the characters of a pattern.
            'a b', 'ab', 'a-b', 'a_b', 'a.b', 'a,b', 'a/b', 'a\\b', 'a%b', 'a*b', 'a?b', 'a  b', ' a', 'a ', '  ', '(a)', '[a]', '#a', '@a', '$a', '"a"', "a'b", 'a:b', 'a+b', 'a&b',
            'a|b', 'a~b', '^a', 'a$', '--', '..', '__', '%%', '**', '??', '\\\\', '.*', '.?', 'Zestaw #!# 1', 'Plecak \\kółko', 'Kijki a.b', 'Bidon ab-cd', 'Zestaw a_b', 'A-B', 'a - b',
            'b a', 'ba', 'Ab', 'aB', 'AB', 'Ab Cd', 'ab cd', 'abc', 'ab-c', 'a bc', 'a.b.c', 'a_b_c',
            // Ligatures and the characters that change when lowered.
            'İstanbul', 'istanbul', 'ISTANBUL', 'ß', 'ss', 'SS', 'ẞ', 'Straße', 'strasse', 'STRASSE', 'ǅ title case', 'ǆ', 'Ǆ', 'ǅ', 'Ⅷ', 'ⅷ', 'Ω', 'ω', 'Σσς', 'ΣΑΣ', 'ΟΔΟΣ', 'οδος',
            "\u{212A}elvin", 'kelvin', 'Kelvin', 'ﬁ', 'fi', 'ﬃ', 'æ', 'Æ', 'ae', 'Œuf', 'oeuf',
            // Other alphabets, accents, emoji and CJK.
            'Ünicode', 'Über', 'uber', 'Éclair', 'eclair', 'ñandú', 'nandu', 'Å', 'a°', 'Привет', 'привет', 'ПРИВЕТ', 'Ελλάδα', 'ελλάδα',
            "Cafe\u{301}", 'Café', 'cafe', '日本語', '漢字', '日本', '😀', 'emoji 😀 smile', '😀😀', '😀a', "a\u{200B}b",
        ];
    }
}
