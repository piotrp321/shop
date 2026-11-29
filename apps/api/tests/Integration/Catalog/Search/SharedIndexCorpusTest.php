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
 */
final class SharedIndexCorpusTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    /** The phrases of one `_msearch`. */
    private const int PHRASES_PER_REQUEST = 100;

    private Connection $connection;
    /** @var array<string, string> the id of every name of the corpus */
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
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        foreach (self::corpus() as $position => $name) {
            $id = \sprintf('00000000-0000-4000-8000-%012x', $position + 1);
            $this->ids[$id] = $name;
            $this->connection->executeStatement('INSERT INTO corpus (id, name) VALUES (?, ?)', [$id, $name]);
            $indexer->index(new ProductDocument($id, 1, $name, 'slug-'.$position, '', 'c', 'c', ['c'], ['c'], null, [], [], null, ProductStatus::Published));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS pg_temp.corpus');
        parent::tearDown();
    }

    public function testTheOrderOfTheSortKeyAndTheIdIsTheOrderOfTheNameAndTheIdInPostgreSql(): void
    {
        $expected = $this->connection->fetchFirstColumn('SELECT id FROM corpus ORDER BY name, id');

        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            'size' => 1000,
            '_source' => false,
            'sort' => [['name_order' => 'asc'], ['id' => 'asc']],
        ]]);
        \assert($response instanceof Elasticsearch);
        $hits = $response->asArray()['hits']['hits'] ?? null;
        \assert(\is_array($hits));
        $actual = array_map(static fn (mixed $hit): mixed => \is_array($hit) ? ($hit['_id'] ?? null) : null, $hits);

        self::assertCount(\count(self::corpus()), $actual);
        self::assertSame($this->names($expected), $this->names($actual), 'The order of name_order, id differs from ORDER BY name, id.');

        // The same in the other direction: the keyset of a descending sort reads the same index.
        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            'size' => 1000,
            '_source' => false,
            'sort' => [['name_order' => 'desc'], ['id' => 'desc']],
        ]]);
        \assert($response instanceof Elasticsearch);
        $hits = $response->asArray()['hits']['hits'] ?? null;
        \assert(\is_array($hits));
        $descending = array_map(static fn (mixed $hit): mixed => \is_array($hit) ? ($hit['_id'] ?? null) : null, $hits);
        self::assertSame($this->names($this->connection->fetchFirstColumn('SELECT id FROM corpus ORDER BY name DESC, id DESC')), $this->names($descending));
    }

    public function testTheLowerCaseOfElasticsearchIsTheLowerOfPostgreSql(): void
    {
        $differences = [];
        foreach ($this->connection->fetchAllKeyValue('SELECT name, lower(name) FROM corpus') as $name => $lower) {
            $name = (string) $name;
            $response = self::esClient()->indices()->analyze(['body' => ['tokenizer' => 'keyword', 'filter' => ['lowercase'], 'text' => $name]]);
            \assert($response instanceof Elasticsearch);
            $token = $response->asArray()['tokens'][0]['token'] ?? null;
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
            $lower = (string) $this->connection->fetchOne('SELECT lower(?::text)', [$name]);
            self::assertSame(mb_strlen($name), mb_strlen($lower), $name);
        }
    }

    public function testAPhraseOfTheNgramFieldFindsTheNamesThatILikeFinds(): void
    {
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
            foreach (array_values($chunk) as $position => $phrase) {
                $part = $responses[$position];
                \assert(\is_array($part));
                self::assertArrayNotHasKey('error', $part, \sprintf('Phrase %s', json_encode($phrase, \JSON_UNESCAPED_UNICODE)));
                $hits = $part['hits']['hits'];
                \assert(\is_array($hits));
                $actual = array_map(static fn (mixed $hit): string => \is_array($hit) && \is_string($hit['_id']) ? $hit['_id'] : '', $hits);
                sort($actual);

                $expected = $this->connection->fetchFirstColumn(
                    'SELECT id FROM corpus WHERE name ILIKE ? ORDER BY id',
                    ['%'.strtr($phrase, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']).'%'],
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
