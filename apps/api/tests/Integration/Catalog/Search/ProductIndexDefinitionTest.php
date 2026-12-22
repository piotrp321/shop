<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\IndexOutcome;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\ProductSort;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ProductFacetTokens;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\Infrastructure\Search\ProductNameOrder;
use App\Catalog\Infrastructure\Search\ProductSearchQuery;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;

/**
 * The analysis and the mapping of a product index on the real Elasticsearch (with the analysis-stempel plugin).
 */
final class ProductIndexDefinitionTest extends TestCase
{
    use UsesTemporarySearchAlias;

    private const string ID = '0198a1f0-0000-7000-8000-000000000001';

    public function testTextFieldsAreStemmedInPolish(): void
    {
        $this->maintenance()->setup();

        foreach (['name', 'category_names', 'short_description'] as $field) {
            self::assertSame($this->tokens($field, 'kurtki'), $this->tokens($field, 'kurtka'), $field);
            self::assertSame($this->tokens($field, 'Kurtki'), $this->tokens($field, 'kurtkami'), $field);
        }
    }

    public function testFoldedSubfieldsDropPolishCharactersWithoutStemming(): void
    {
        $this->maintenance()->setup();

        foreach (['name.folded', 'category_names.folded', 'short_description.folded'] as $field) {
            self::assertSame(['spiwor', 'zolty'], $this->tokens($field, 'Śpiwór ŻÓŁTY'), $field);
            self::assertSame(['kurtki'], $this->tokens($field, 'kurtki'), $field);
        }
    }

    public function testANewIndexHasFourShardsIsSortedByTheCategoryPathAndDoesNotIndexIt(): void
    {
        $this->maintenance()->setup();
        $index = $this->maintenance()->activeIndex();

        $settings = self::esClient()->indices()->getSettings(['index' => $index]);
        \assert($settings instanceof Elasticsearch);
        self::assertSame('4', self::at($settings->asArray(), $index, 'settings', 'index', 'number_of_shards'));
        self::assertSame('sort_path', self::at($settings->asArray(), $index, 'settings', 'index', 'sort', 'field'));
        self::assertSame('asc', self::at($settings->asArray(), $index, 'settings', 'index', 'sort', 'order'));

        $mapping = self::esClient()->indices()->getMapping(['index' => $index]);
        \assert($mapping instanceof Elasticsearch);
        self::assertSame(['type' => 'keyword', 'index' => false], self::at($mapping->asArray(), $index, 'mappings', 'properties', 'sort_path'));
    }

    public function testTheMappingHasTheFieldsOfTheAdminListAndTheSubstringSubfield(): void
    {
        $this->maintenance()->setup();
        $index = $this->maintenance()->activeIndex();

        $mapping = self::esClient()->indices()->getMapping(['index' => $index]);
        \assert($mapping instanceof Elasticsearch);
        $properties = self::at($mapping->asArray(), $index, 'mappings', 'properties');

        // Indexed, so that the sort skips the documents that cannot enter the page (spec es-index, variant N2).
        self::assertSame(['type' => 'keyword'], self::at($properties, 'name_order'));
        self::assertSame(['type' => 'long'], self::at($properties, 'updated_at'));
        self::assertSame(['type' => 'boolean'], self::at($properties, 'has_images'));
        // The version of the product: only its doc values are read (docvalue_fields), never searched.
        self::assertSame(['type' => 'long', 'index' => false], self::at($properties, 'product_version'));
        // The sort reads the doc values and the conditions the indexed terms, so neither is kept in the _source that every
        // hit of the store would carry.
        self::assertSame(['name_order', 'id_hi', 'id_lo', 'facets', 'buy_facets', 'pair_any', 'pair_buy', 'attrs', 'buy_prices', 'skus'], self::at($mapping->asArray(), $index, 'mappings', '_source', 'excludes'));
        // The search by a code or a SKU matches the indexed terms; the row of the list reads the rest from the _source only.
        self::assertSame(['type' => 'keyword', 'doc_values' => false], self::at($properties, 'code'));
        self::assertSame(['type' => 'keyword', 'doc_values' => false], self::at($properties, 'skus'));
        self::assertSame(['type' => 'keyword', 'index' => false, 'doc_values' => false], self::at($properties, 'main_category_name'));
        self::assertSame(['type' => 'integer', 'index' => false, 'doc_values' => false], self::at($properties, 'variant_count'));
        $ngram = self::at($properties, 'name', 'fields', 'ng');
        self::assertIsArray($ngram);
        self::assertSame('text', $ngram['type'] ?? null);
        self::assertFalse($ngram['norms'] ?? null);
        self::assertSame('name_ngram', $ngram['analyzer'] ?? null);

        $settings = self::esClient()->indices()->getSettings(['index' => $index]);
        \assert($settings instanceof Elasticsearch);
        $analysis = self::at($settings->asArray(), $index, 'settings', 'index', 'analysis');
        $tokenizer = self::at($analysis, 'tokenizer', 'name_ngram');
        self::assertIsArray($tokenizer);
        self::assertSame('ngram', $tokenizer['type'] ?? null);
        self::assertSame('2', $tokenizer['min_gram'] ?? null);
        self::assertSame('3', $tokenizer['max_gram'] ?? null);
        // Every character is a token character: the setting is empty or absent.
        self::assertSame([], $tokenizer['token_chars'] ?? []);
        self::assertSame(['lowercase'], self::at($analysis, 'analyzer', 'name_ngram', 'filter'));
    }

    public function testTheSubstringSubfieldTurnsTheNameIntoLowerCaseGramsOfTwoAndThreeCharacters(): void
    {
        $this->maintenance()->setup();

        // Every character is a token character: the space, the punctuation and the Polish characters take part.
        self::assertSame(['ab', 'ab ', 'b ', 'b .', ' .'], $this->tokens('name.ng', 'Ab .'));
        self::assertSame(['żó', 'żół', 'ół', 'ółć', 'łć'], $this->tokens('name.ng', 'ŻÓŁć'));
        self::assertSame(['a%', 'a%b', '%b'], $this->tokens('name.ng', 'a%b'));
        self::assertSame([], $this->tokens('name.ng', 'a'));
    }

    public function testTheSuggestionsMatchAPrefixOfTheNameOrTheBrandAndTheTypoFieldJoinsTheFieldsOfThePhrase(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document(brand: 'Zanrovik'));
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        // Z8: every word, the last one a prefix of a word of the name or the brand from two characters on.
        self::assertSame(1, $this->countMatching(['match_bool_prefix' => ['suggest' => ['query' => 'kurtka za', 'operator' => 'and']]]));
        self::assertSame(1, $this->countMatching(['match_bool_prefix' => ['suggest' => ['query' => 'pu', 'operator' => 'and']]]));
        // The short description is not a suggestion.
        self::assertSame(0, $this->countMatching(['match_bool_prefix' => ['suggest' => ['query' => 'ciep', 'operator' => 'and']]]));
        // Z5 with typos: the words of the brand, the category names and the name in one field, Polish characters optional.
        $typo = ['operator' => 'and', 'fuzziness' => 'AUTO', 'prefix_length' => 1];
        self::assertSame(1, $this->countMatching(['match' => ['typo' => ['query' => 'zanrovk odziez puchowa', ...$typo]]]));
        self::assertSame(0, $this->countMatching(['match' => ['typo' => ['query' => 'zanrovk rower', ...$typo]]]));
    }

    public function testTheDefinitionHashIsNotTheOneOfTheDefinitionWithoutTheAdminListFields(): void
    {
        // An index built from the earlier definition is outdated: setup reports it and only a rebuild replaces it.
        self::assertNotSame('e0905545b52a436d17bcc5aca9b74f49881be27328a03c172284e90a6987e48e', new ProductIndexDefinition(0)->hash());
    }

    public function testTheAdminListFieldsAreStoredAndTheSortKeyOrdersTheDocuments(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document(name: 'Żel', id: self::ID, updatedAt: 1_764_417_296_123_456));
        $this->indexer()->index(self::document(name: 'ab', id: '0198a1f0-0000-7000-8000-000000000002', mainImage: ['key' => 'originals/a.jpg', 'alt' => 'A']));
        $this->indexer()->index(self::document(name: 'Ab', id: '0198a1f0-0000-7000-8000-000000000003'));
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        \assert(\is_array($source));
        self::assertArrayNotHasKey('name_order', $source, 'The sort key is kept in the doc values only.');
        self::assertSame(1_764_417_296_123_456, $source['updated_at']);
        self::assertFalse($source['has_images']);

        $response = self::esClient()->search(['index' => $this->alias(), 'body' => ['sort' => [['name_order' => 'asc'], ['id' => 'asc']], '_source' => ['name']]]);
        \assert($response instanceof Elasticsearch);
        $hits = self::at($response->asArray(), 'hits', 'hits');
        \assert(\is_array($hits));
        self::assertSame(['ab', 'Ab', 'Żel'], array_map(static fn (mixed $hit): mixed => \is_array($hit) ? self::at($hit, '_source', 'name') : null, $hits));
        self::assertSame(
            1,
            $this->countMatching(['bool' => ['filter' => [['term' => ['has_images' => true]]]]]),
        );
    }

    public function testTheLongestNamesWithTheWidestKeysAreIndexedAndTheirKeysFitTheLimitOfADocValue(): void
    {
        $this->maintenance()->setup();
        // The names of the maximal length (ProductName::MAX_LENGTH) of the characters that make the keys longest: U+FDFA
        // expands to eighteen letters, a character of four bytes has the widest bytes of the name, and the Hangul syllable
        // and the CJK extension have implicit weights.
        $names = [
            str_repeat("\u{FDFA}", 200),
            str_repeat("\u{1F600}", 200),
            str_repeat("\u{20000}", 200),
            str_repeat("\u{AC00}", 200),
            str_repeat('Ż', 200),
        ];
        foreach ($names as $position => $name) {
            self::assertSame(200, mb_strlen($name));
            $this->indexer()->index(self::document(name: $name, id: \sprintf('0198a1f0-0000-7000-8000-%012d', $position + 1)));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            '_source' => false,
            'docvalue_fields' => ['name_order'],
            'sort' => [['name_order' => 'asc'], ['id' => 'asc']],
        ]]);
        \assert($response instanceof Elasticsearch);
        $hits = self::at($response->asArray(), 'hits', 'hits');
        \assert(\is_array($hits));
        self::assertCount(\count($names), $hits);
        $keys = array_map(static fn (mixed $hit): mixed => \is_array($hit) ? self::at($hit, 'fields', 'name_order', '0') : null, $hits);
        foreach ($keys as $key) {
            self::assertIsString($key);
            // The limit of a term and of a value of the doc values of Lucene is 32766 bytes.
            self::assertLessThan(32_766, \strlen($key));
        }
        $sorted = array_map(static fn (mixed $key): string => \is_string($key) ? $key : '', $keys);
        $inOrder = $sorted;
        sort($inOrder, \SORT_STRING);
        self::assertSame($inOrder, $sorted);
        self::assertEqualsCanonicalizing(array_map(ProductNameOrder::of(...), $names), $keys);
    }

    /**
     * Products with the same name and price come in the order of their ids in every sort of the listing, also when the
     * ids differ in the sign bit of a half of the numbers of the id.
     */
    public function testTheListingBreaksTiesOfTheNameAndThePriceByTheId(): void
    {
        $this->maintenance()->setup();
        $ids = ['ffffffff-0000-7000-8000-000000000001', '0198a1f0-0000-7000-8000-000000000002', '0198a1f0-0000-7000-7fff-000000000003', '80000000-0000-7000-8000-000000000004', '7fffffff-0000-7000-8000-000000000005'];
        foreach ($ids as $id) {
            $this->indexer()->index(self::document(id: $id));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
        sort($ids, \SORT_STRING);

        foreach ([ProductSort::Name, ProductSort::PriceAsc, ProductSort::PriceDesc, ProductSort::Relevance] as $sort) {
            [[$header, $page]] = new ProductSearchQuery(new ProductSearchCriteria(1, 10, phrase: ProductSort::Relevance === $sort ? 'kurtka' : null, sort: $sort))->pageSearches(0, 10);
            $response = $this->searchPage($header, $page);
            $hits = self::at($response->asArray(), 'hits', 'hits');
            \assert(\is_array($hits));

            self::assertSame($ids, array_map(static fn (mixed $hit): mixed => \is_array($hit) ? $hit['_id'] ?? null : null, $hits), $sort->value);
        }
    }

    /**
     * Until the rebuild after a deploy the alias points at an index of the previous definition, without id_hi and id_lo:
     * the listing still answers (ties unbroken) instead of failing on a sort by an unmapped field.
     */
    public function testTheListingWorksOnAnIndexWithoutTheNumbersOfTheId(): void
    {
        $body = new ProductIndexDefinition(0)->body();
        $mappings = $body['mappings'];
        \assert(\is_array($mappings['properties'] ?? null));
        unset($mappings['properties']['id_hi'], $mappings['properties']['id_lo']);
        $mappings['_source'] = ['excludes' => ['name_order']];
        self::esClient()->indices()->create(['index' => $this->alias().'-previous', 'body' => ['settings' => $body['settings'], 'mappings' => $mappings, 'aliases' => [$this->alias() => new \stdClass()]]]);
        foreach (['0198a1f0-0000-7000-8000-000000000002', self::ID] as $id) {
            $source = ProductIndexDefinition::source(self::document(id: $id));
            unset($source['id_hi'], $source['id_lo']);
            self::esClient()->index(['index' => $this->alias().'-previous', 'id' => $id, 'body' => $source, 'refresh' => 'true']);
        }

        foreach (ProductSort::cases() as $sort) {
            [[$header, $page]] = new ProductSearchQuery(new ProductSearchCriteria(1, 10, phrase: ProductSort::Relevance === $sort ? 'kurtka' : null, sort: $sort))->pageSearches(0, 10);
            $response = $this->searchPage($header, $page);

            self::assertCount(2, \is_array($hits = self::at($response->asArray(), 'hits', 'hits')) ? $hits : [], $sort->value);
        }
    }

    public function testTheVersionOfTheProductIsReadFromTheDocValues(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document(productVersion: 7));
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            '_source' => false,
            'docvalue_fields' => ['product_version'],
            'query' => ['ids' => ['values' => [self::ID]]],
        ]]);
        \assert($response instanceof Elasticsearch);

        self::assertSame([7], self::at($response->asArray(), 'hits', 'hits', '0', 'fields', 'product_version'));
    }

    public function testThePathOfTheMainCategoryIsStoredAsTheSortKeyAndReadBack(): void
    {
        $this->maintenance()->setup();
        $document = self::document();

        self::assertSame('p/c', ProductIndexDefinition::source($document)['sort_path']);
        $this->indexer()->index($document);

        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        \assert(\is_array($source));
        self::assertSame('p/c', $source['sort_path']);
        self::assertEquals($document, ProductIndexDefinition::document($source));
    }

    public function testADocumentWithVariantsIsStoredAndReadBack(): void
    {
        $this->maintenance()->setup();
        $document = self::document();

        self::assertSame(IndexOutcome::Indexed, $this->indexer()->index($document));

        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        self::assertIsArray($source);
        self::assertSame(['Odzież', 'Kurtki'], $source['category_names']);
        self::assertSame(19_900, $source['from_gross']);
        self::assertSame([
            ['gross' => 18_900, 'purchasable' => false, 'options' => ["Kolor\u{1F}czarne", "Rozmiar\u{1F}42"], 'axes' => ['Kolor', 'Rozmiar']],
            ['gross' => 19_900, 'purchasable' => true, 'options' => ["Kolor\u{1F}Białe", "Rozmiar\u{1F}43"], 'axes' => ['Kolor', 'Rozmiar']],
            ['purchasable' => false, 'options' => ["Kolor\u{1F}zielone", "Rozmiar\u{1F}44"], 'axes' => ['Kolor', 'Rozmiar']],
        ], $source['variants']);
        self::assertEquals($document, ProductIndexDefinition::document($source));
    }

    public function testADraftIsStoredWithItsStatusAndReadBack(): void
    {
        $this->maintenance()->setup();
        $document = self::document(status: ProductStatus::Draft);

        self::assertSame(IndexOutcome::Indexed, $this->indexer()->index($document));

        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        self::assertIsArray($source);
        self::assertSame('draft', $source['status']);
        self::assertEquals($document, ProductIndexDefinition::document($source));
        self::assertSame('published', ProductIndexDefinition::source(self::document())['status']);
    }

    public function testASourceWithoutAKnownStatusDoesNotMatchTheDefinition(): void
    {
        $source = ProductIndexDefinition::source(self::document());

        foreach ([null, 'archived', 1] as $status) {
            try {
                ProductIndexDefinition::document([...$source, 'status' => $status]);
                self::fail('Expected SearchIndexError.');
            } catch (SearchIndexError) {
            }
        }
        unset($source['status']);
        $this->expectException(SearchIndexError::class);
        ProductIndexDefinition::document($source);
    }

    public function testADocumentWithoutAFromPriceHasNoSuchField(): void
    {
        $this->maintenance()->setup();
        $document = self::document(fromGross: null, variants: [new VariantDocument(null, false, [])]);

        $this->indexer()->index($document);

        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored['_source'];
        self::assertIsArray($source);
        self::assertArrayNotHasKey('from_gross', $source);
        self::assertSame([['purchasable' => false, 'options' => [], 'axes' => []]], $source['variants']);
        self::assertArrayNotHasKey('max_gross', $source);
        self::assertFalse($source['purchasable']);
        self::assertEquals($document, ProductIndexDefinition::document($source));
    }

    public function testVariantConditionsMatchOneVariantNotTwo(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document());
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        // Black exists and a purchasable variant exists, but not a purchasable black one.
        self::assertSame(0, $this->countVariants([
            ['term' => ['variants.options' => "Kolor\u{1F}czarne"]],
            ['term' => ['variants.purchasable' => true]],
        ]));
        self::assertSame(1, $this->countVariants([
            ['term' => ['variants.options' => "Kolor\u{1F}Białe"]],
            ['term' => ['variants.purchasable' => true]],
            ['range' => ['variants.gross' => ['lte' => 19_900]]],
        ]));
        // Options keep the case of Catalog.
        self::assertSame(0, $this->countVariants([['term' => ['variants.options' => "Kolor\u{1F}białe"]]]));
    }

    public function testTheFacetTokensAreStoredAndFoundByTermsAndRanges(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document());
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        $source = self::esClient()->get(['index' => $this->alias(), 'id' => self::ID]);
        \assert($source instanceof Elasticsearch);
        self::assertTrue(self::at($source->asArray(), '_source', 'purchasable'));
        $stored = self::at($source->asArray(), '_source');
        self::assertIsArray($stored);
        self::assertArrayNotHasKey('buy_prices', $stored, 'The prices to filter by are kept in the index only.');
        self::assertSame(19_900, self::at($source->asArray(), '_source', 'max_gross'));

        // The token of an option holds the separator U+001F, the one of a pair U+001E; both are found as they are.
        self::assertSame(1, $this->countMatching(['term' => ['facets' => "Kolor\u{1F}czarne"]]));
        self::assertSame(1, $this->countMatching(['term' => ['facets' => '@Rozmiar']]));
        self::assertSame(1, $this->countMatching(['term' => ['facets' => '#p']]));
        self::assertSame(1, $this->countMatching(['term' => ['facets' => '$']]));
        self::assertSame(0, $this->countMatching(['term' => ['facets' => "Kolor\u{1F}biale"]]));
        // Only the purchasable variant feeds the buy fields.
        self::assertSame(0, $this->countMatching(['term' => ['buy_facets' => "Kolor\u{1F}czarne"]]));
        self::assertSame(1, $this->countMatching(['term' => ['buy_facets' => "Kolor\u{1F}Białe"]]));
        self::assertSame(0, $this->countMatching(['term' => ['buy_facets' => '$']]));
        self::assertSame(1, $this->countMatching(['term' => ['pair_buy' => "Kolor\u{1F}Białe\u{1E}Rozmiar\u{1F}43"]]));
        self::assertSame(0, $this->countMatching(['term' => ['pair_buy' => "Kolor\u{1F}czarne\u{1E}Rozmiar\u{1F}42"]]));
        self::assertSame(1, $this->countMatching(['term' => ['pair_any' => "Kolor\u{1F}czarne\u{1E}Rozmiar\u{1F}42"]]));
        // The same two options of two different variants are not a pair.
        self::assertSame(0, $this->countMatching(['term' => ['pair_any' => "Kolor\u{1F}czarne\u{1E}Rozmiar\u{1F}43"]]));
        self::assertSame(1, $this->countMatching(['term' => ['purchasable' => true]]));
        self::assertSame(1, $this->countMatching(['range' => ['buy_prices' => ['gte' => 19_000, 'lte' => 20_000]]]));
        self::assertSame(0, $this->countMatching(['range' => ['buy_prices' => ['gte' => 18_000, 'lte' => 19_000]]]));
        self::assertSame(1, $this->countMatching(['term' => ['max_gross' => 19_900]]));
    }

    public function testThePatternsOfTheTokensMatchOnlyWhatTheyShouldAmongNamesWithSyntaxCharacters(): void
    {
        $this->maintenance()->setup();
        $this->indexer()->index(self::document(variants: [
            new VariantDocument(100, true, ["Kolor\u{1F}czarne", "Wymiar (cm)\u{1F}50.*"]),
            new VariantDocument(200, true, ["Kolor\u{1F}czarne", "Wymiar (cm)\u{1F}500"]),
            new VariantDocument(300, false, ["Kolor ramy\u{1F}złoty"]),
            new VariantDocument(400, true, ["#Kolor\u{1F}\$x"]),
        ]));
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        // An axis is not matched by another axis that starts with its name, nor by a dot or a bracket standing for
        // characters.
        self::assertEqualsCanonicalizing(["Kolor\u{1F}czarne"], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('Kolor')));
        self::assertEqualsCanonicalizing(["Kolor ramy\u{1F}złoty"], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('Kolor ramy')));
        self::assertEqualsCanonicalizing(["Wymiar (cm)\u{1F}50.*", "Wymiar (cm)\u{1F}500"], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('Wymiar (cm)')));
        self::assertSame([], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('Wymiar .cm.')));
        self::assertSame([], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('.*')));
        self::assertEqualsCanonicalizing(["#Kolor\u{1F}\$x"], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('#Kolor')));
        self::assertSame([], $this->buckets('facets', ProductFacetTokens::optionsOfAxisPattern('Kolo')));

        // The partners of one option on pair_any: only the tokens that begin with that option and the separator.
        self::assertEqualsCanonicalizing(
            ["Kolor\u{1F}czarne\u{1E}Wymiar (cm)\u{1F}50.*", "Kolor\u{1F}czarne\u{1E}Wymiar (cm)\u{1F}500", "Kolor\u{1F}czarne\u{1E}@Wymiar (cm)"],
            $this->buckets('pair_any', ProductFacetTokens::pairPartnersPattern('Kolor', 'czarne')),
        );
        self::assertEqualsCanonicalizing(
            ["Wymiar (cm)\u{1F}50.*\u{1E}Kolor\u{1F}czarne", "Wymiar (cm)\u{1F}50.*\u{1E}@Kolor"],
            $this->buckets('pair_any', ProductFacetTokens::pairPartnersPattern('Wymiar (cm)', '50.*')),
        );
        self::assertSame([], $this->buckets('pair_any', ProductFacetTokens::pairPartnersPattern('Wymiar (cm)', '50.')));
    }

    public function testAProductBreakingARuleOfTheModelIsRefusedAndNothingIsWritten(): void
    {
        $this->maintenance()->setup();
        $document = self::document(variants: [
            new VariantDocument(100, true, ["Kolor\u{1F}czarne"]),
            new VariantDocument(200, true, ["Kolor\u{1F}czarne"]),
        ]);

        try {
            $this->indexer()->index($document);
            self::fail('Expected SearchIndexError.');
        } catch (SearchIndexError $e) {
            self::assertStringContainsString(self::ID, $e->getMessage());
        }
        self::assertSame(0, $this->countAll());
    }

    /**
     * The value at the nested keys of a decoded response, null when any level is missing.
     */
    private static function at(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $field, string $text): array
    {
        $response = self::esClient()->indices()->analyze(['index' => $this->alias(), 'body' => ['field' => $field, 'text' => $text]]);
        \assert($response instanceof Elasticsearch);
        $tokens = $response->asArray()['tokens'] ?? null;
        \assert(\is_array($tokens));

        return array_map(static fn (mixed $token): string => \is_array($token) && \is_string($token['token']) ? $token['token'] : '', array_values($tokens));
    }

    /**
     * @param list<array<string, mixed>> $conditions
     */
    private function countVariants(array $conditions): int
    {
        $response = self::esClient()->count(['index' => $this->alias(), 'body' => [
            'query' => ['nested' => ['path' => 'variants', 'query' => ['bool' => ['filter' => $conditions]]]],
        ]]);
        \assert($response instanceof Elasticsearch);
        $count = $response['count'];
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function countMatching(array $query): int
    {
        $response = self::esClient()->count(['index' => $this->alias(), 'body' => ['query' => $query]]);
        \assert($response instanceof Elasticsearch);
        $count = $response['count'];
        \assert(\is_int($count));

        return $count;
    }

    private function countAll(): int
    {
        self::esClient()->indices()->refresh(['index' => $this->alias()]);

        return $this->countMatching(['match_all' => new \stdClass()]);
    }

    /**
     * The terms of a field that match the regular expression, across all documents.
     *
     * @return list<string>
     */
    private function buckets(string $field, string $include): array
    {
        $response = self::esClient()->search(['index' => $this->alias(), 'body' => [
            'size' => 0,
            'aggs' => ['tokens' => ['terms' => ['field' => $field, 'include' => $include, 'size' => 100]]],
        ]]);
        \assert($response instanceof Elasticsearch);
        $buckets = self::at($response->asArray(), 'aggregations', 'tokens', 'buckets');
        \assert(\is_array($buckets));

        return array_values(array_map(static fn (mixed $bucket): string => \is_array($bucket) && \is_string($bucket['key'] ?? null) ? $bucket['key'] : '', $buckets));
    }

    private function indexer(): ElasticsearchProductIndexer
    {
        return new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias());
    }

    /**
     * @param list<VariantDocument>|null           $variants
     * @param array{key: string, alt: string}|null $mainImage
     */
    private static function document(?int $fromGross = 19_900, ?array $variants = null, ProductStatus $status = ProductStatus::Published, string $name = 'Kurtka puchowa', string $id = self::ID, int $updatedAt = 0, ?array $mainImage = null, int $productVersion = 0, ?string $brand = null): ProductDocument
    {
        return new ProductDocument(
            id: $id,
            version: 1_762_400_000_123_456,
            name: $name,
            publicId: 7,
            shortDescription: 'Ciepła kurtka na zimę',
            mainCategoryId: 'c',
            mainCategoryPath: 'p/c',
            categoryIds: ['c'],
            categoryAncestorIds: ['p', 'c'],
            mainImage: $mainImage,
            categoryNames: ['Odzież', 'Kurtki'],
            variants: $variants ?? [
                new VariantDocument(18_900, false, ["Kolor\u{1F}czarne", "Rozmiar\u{1F}42"]),
                new VariantDocument(19_900, true, ["Kolor\u{1F}Białe", "Rozmiar\u{1F}43"]),
                new VariantDocument(null, false, ["Kolor\u{1F}zielone", "Rozmiar\u{1F}44"]),
            ],
            fromGross: $fromGross,
            status: $status,
            updatedAt: $updatedAt,
            productVersion: $productVersion,
            brand: $brand,
        );
    }

    /**
     * The page search with the search type of its header (the global scores of a phrase), as the _msearch of the listing
     * sends it.
     *
     * @param array<array-key, mixed> $header
     * @param array<array-key, mixed> $page
     */
    private function searchPage(array $header, array $page): Elasticsearch
    {
        $params = ['index' => $this->alias(), 'body' => $page];
        if (isset($header['search_type']) && \is_string($header['search_type'])) {
            $params['search_type'] = $header['search_type'];
        }
        $response = self::esClient()->search($params);
        \assert($response instanceof Elasticsearch);

        return $response;
    }
}
