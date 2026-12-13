<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Query\BackofficeOfferFilter;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\ProductCursor;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductFacts;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Application\Search\VariantFacts;
use App\Catalog\Domain\Category\CategoryPath;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The list of the panel from the index is the list from the database (docs/features/admin-queries/spec.md, "Zapytanie
 * panelu", D11, D14): on one corpus ElasticsearchBackofficeProductSource gives the same rows, in the same order, with
 * the same cursors and counts as DbalBackofficeProductSource, for every combination of the phrase, the category (the main
 * one and an additional one, in the subtree), the status, the products without images and both directions of both sorts,
 * walking the pages by the cursor to the end; a cursor issued by one of them continues on the other.
 *
 * The names are made of what the order of the index shares with PostgreSQL (D11: Polish letters, both cases, digits and the
 * ASCII punctuation of SharedIndexCorpusTest::SAFE_CHARACTERS), with names that are equal, whose order the id decides.
 */
final class ElasticsearchBackofficeProductSourceTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    private const string ROOT = '00000000-0000-4000-8000-0000000000a1';
    private const string LEFT = '00000000-0000-4000-8000-0000000000a2';
    private const string LEAF = '00000000-0000-4000-8000-0000000000a3';
    private const string RIGHT = '00000000-0000-4000-8000-0000000000a4';
    private const string EMPTY = '00000000-0000-4000-8000-0000000000a5';
    private const int PAGE = 4;

    private Connection $connection;
    private DbalBackofficeProductSource $database;
    private ElasticsearchBackofficeProductSource $index;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->database = new DbalBackofficeProductSource($connection, new BoundedCounter($connection));

        $this->maintenance()->setup();
        $this->seed();
        $this->indexEverything();
        $this->index = new ElasticsearchBackofficeProductSource(self::clientFactory()->create(5.0), $this->alias(), new ProductIndexDefinition(0));
    }

    public function testPagesAndCountsAreThoseOfTheDatabaseForEveryCombinationOfTheFilters(): void
    {
        $categories = ['none' => null, 'root' => self::path(self::ROOT), 'leaf' => self::path(self::ROOT, self::LEFT, self::LEAF), 'right' => self::path(self::RIGHT), 'empty' => self::path(self::EMPTY)];
        $statuses = ['both' => null, 'published' => ProductStatus::Published, 'draft' => ProductStatus::Draft];
        $compared = 0;
        // Besides the phrases: a code by the rule of the code (stored KOD-8), the code of the id of a product stored without one,
        // a SKU by its rule (stored SKU-10) and the code of a product that also has the phrase in the name of others.
        foreach (['ter', 'ŁÓDŹ', '#!#', '0%', null, 'kod-8', '00000000000040008000000000000001', ' sku-10 ', 'KOD-16'] as $term) {
            foreach ($categories as $categoryLabel => $category) {
                foreach ($statuses as $statusLabel => $status) {
                    foreach ([false, true] as $withoutImages) {
                        $where = \sprintf('phrase %s, category %s, status %s, %s', json_encode($term, \JSON_UNESCAPED_UNICODE), $categoryLabel, $statusLabel, $withoutImages ? 'without images' : 'any images');
                        foreach ([10_000, 3] as $limit) {
                            self::assertEquals(
                                $this->database->count($term, $category, $status, $withoutImages, $limit),
                                $this->index->count($term, $category, $status, $withoutImages, $limit),
                                'count to '.$limit.' of '.$where,
                            );
                        }
                        foreach (array_filter(ProductSort::cases(), static fn (ProductSort $sort): bool => !$sort->byPrice()) as $sort) {
                            $this->assertSamePages($term, $category, $status, $sort, $withoutImages, $where);
                            ++$compared;
                        }
                    }
                }
            }
        }
        self::assertSame(9 * 5 * 3 * 2 * 4, $compared);
        // The terms of the codes find their products (the comparison above holds for empty pages too).
        foreach (['kod-8' => 8, '00000000000040008000000000000001' => 1, ' sku-10 ' => 10] as $term => $number) {
            self::assertContains(\sprintf('00000000-0000-4000-8000-%012d', $number), array_map(static fn (BackofficeProduct $product): string => $product->id, $this->index->page((string) $term, null, null, null, ProductSort::Name, 10)), (string) $term);
        }
    }

    public function testTheOfferFiltersAndThePriceSortCoverTheDraftsAndWalkByTheCursor(): void
    {
        // Two drafts (7, 14) and two published products (1, 2) with offers; every other product has none.
        $cheapDraft = $this->offer(7, 'Halny', 5000, true);
        $published = $this->offer(1, 'Halny', 19900, true);
        $other = $this->offer(2, 'Kross', 12000, true);
        $notForSale = $this->offer(14, 'Kross', 30000, false);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
        $page = fn (BackofficeOfferFilter $offer, ProductSort $sort = ProductSort::Name): array => self::ids($this->index->page(null, null, null, null, $sort, 100, false, $offer));

        self::assertSame([$cheapDraft, $other, $published], $page(new BackofficeOfferFilter(purchasable: true), ProductSort::Price));
        self::assertEqualsCanonicalizing([$cheapDraft, $published], $page(new BackofficeOfferFilter(brands: ['Halny'])));
        self::assertEqualsCanonicalizing([$other, $published], $page(new BackofficeOfferFilter(priceMin: 10000)));
        // The price of a variant that cannot be bought is no price to filter by.
        self::assertSame([], $page(new BackofficeOfferFilter(priceMin: 25000)));
        self::assertNotContains($notForSale, $page(new BackofficeOfferFilter(brands: ['Kross'], purchasable: true)));
        self::assertEquals(new BoundedCount(87, false), $this->index->count(null, null, null, false, 10_000, new BackofficeOfferFilter(purchasable: false)));
        self::assertEquals(new BoundedCount(1, false), $this->index->count(null, null, ProductStatus::Draft, false, 10_000, new BackofficeOfferFilter(purchasable: true)));
        // The snapshot of the exports takes the same filters.
        $snapshot = $this->index->read(null, null, null, false, null, 100, new BackofficeOfferFilter(brands: ['Halny']));
        $this->index->release($snapshot->cursor);
        self::assertEqualsCanonicalizing([$cheapDraft, $published], $snapshot->productIds);

        foreach ([[ProductSort::Price, [$cheapDraft, $other, $published]], [ProductSort::PriceDescending, [$published, $other, $cheapDraft]]] as [$sort, $priced]) {
            // Walking by the cursor through the products without a price (the last ones) gives every product once.
            $walked = [];
            $after = null;
            do {
                $rows = $this->index->page(null, null, null, $after, $sort, self::PAGE);
                $walked = [...$walked, ...self::ids($rows)];
                $after = [] === $rows ? null : ProductCursor::decode(ProductCursor::after($rows[array_key_last($rows)], $sort)->encode(), $sort);
            } while (null !== $after && \count($walked) < 200);
            self::assertSame($priced, \array_slice($walked, 0, 3), $sort->value);
            self::assertCount(90, $walked, $sort->value);
            self::assertCount(90, array_unique($walked), $sort->value);
        }
    }

    /**
     * @param list<BackofficeProduct> $products
     *
     * @return list<string>
     */
    private static function ids(array $products): array
    {
        return array_map(static fn (BackofficeProduct $p): string => $p->id, $products);
    }

    /**
     * Rewrites the document of the n-th product of the corpus with a brand and one variant of the offer.
     */
    private function offer(int $number, string $brand, int $gross, bool $purchasable): string
    {
        $id = \sprintf('00000000-0000-4000-8000-%012d', $number);
        $source = self::getContainer()->get(ProductSearchSource::class);
        \assert($source instanceof ProductSearchSource);
        $snapshot = $source->find($id);
        \assert(null !== $snapshot);
        $variant = '0195f3a0-0000-7000-8000-'.\sprintf('%012d', $number);
        $snapshot = new ProductSearchSnapshot(
            $snapshot->id, $snapshot->name, $snapshot->publicId, $snapshot->shortDescription, $snapshot->mainCategoryId, $snapshot->additionalCategoryIds,
            $snapshot->categoryPaths, $snapshot->mainImage, $snapshot->categoryNames, [], [['id' => $variant, 'values' => []]], $snapshot->status,
            $snapshot->updatedAt, $snapshot->productVersion, $snapshot->firstPublishedAt, $brand,
        );
        $facts = new ProductFacts($purchasable ? $gross : null, [$variant => new VariantFacts($gross, $purchasable)]);
        new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias())->index(new ProductDocumentBuilder()->build($snapshot, $facts, 2_000_000 + $number));

        return $id;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function phrasesWithSpecialCharacters(): iterable
    {
        foreach (['a.b', 'ab-cd', 'qx', 'a_', '_b', '\\k', 'a\\', '*z', 'a*', 'ę?', 'ąę', 'Zażółć', 'ZAŻÓŁĆ', "'t", '"p', '1 l', 'a b', '[x]', ' 1', '(1)', '100%'] as $phrase) {
            yield (string) json_encode($phrase, \JSON_UNESCAPED_UNICODE) => [$phrase];
        }
    }

    #[DataProvider('phrasesWithSpecialCharacters')]
    public function testAPhraseWithACharacterOfAPatternMatchesAsAPlainPartOfTheName(string $phrase): void
    {
        foreach ([10_000, 2] as $limit) {
            self::assertEquals($this->database->count($phrase, null, null, false, $limit), $this->index->count($phrase, null, null, false, $limit), 'count to '.$limit);
        }
        foreach (array_filter(ProductSort::cases(), static fn (ProductSort $sort): bool => !$sort->byPrice()) as $sort) {
            $this->assertSamePages($phrase, null, null, $sort, false, 'phrase '.json_encode($phrase, \JSON_UNESCAPED_UNICODE));
        }
    }

    public function testACursorIssuedByOneSourceContinuesOnTheOtherInTheSamePlace(): void
    {
        foreach (array_filter(ProductSort::cases(), static fn (ProductSort $sort): bool => !$sort->byPrice()) as $sort) {
            $whole = $this->database->page(null, null, null, null, $sort, 500);
            self::assertGreaterThan(30, \count($whole));

            foreach ([[$this->index, $this->database], [$this->database, $this->index]] as $position => [$first, $second]) {
                $walked = [];
                $after = null;
                $turn = 0;
                do {
                    $source = 0 === $turn % 2 ? $first : $second;
                    $page = $source->page(null, null, null, $after, $sort, self::PAGE + 1);
                    $walked = [...$walked, ...\array_slice($page, 0, self::PAGE)];
                    $after = \count($page) > self::PAGE ? ProductCursor::after($page[self::PAGE - 1], $sort) : null;
                    ++$turn;
                } while (null !== $after && $turn < 200);

                self::assertSame(self::describe($whole), self::describe($walked), \sprintf('the pages by %s, alternating between the sources (start %d)', $sort->value, $position));
            }
        }
    }

    public function testThePageOfTheIndexCarriesTheNameTheCodeAndTheMomentOfTheProducts(): void
    {
        $page = $this->index->page('termos', null, null, null, ProductSort::Name, 3);

        self::assertCount(3, $page);
        foreach ($page as $product) {
            self::assertSame($this->connection->fetchOne('SELECT name FROM catalog_product WHERE id = ?', [$product->id]), $product->name);
            $code = $this->connection->fetchOne('SELECT code FROM catalog_product WHERE id = ?', [$product->id]);
            self::assertSame(DbalBackofficeProductSource::code($product->id, \is_string($code) ? $code : null), $product->code);
            self::assertSame($this->connection->fetchOne("SELECT to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM catalog_product WHERE id = ?", [$product->id]), $product->updatedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'));
        }
    }

    public function testTheRowOfAHitIsTheRowOfTheDatabase(): void
    {
        $page = $this->index->page(null, null, null, null, ProductSort::Name, 100);
        $summaries = $this->database->summaries(array_map(static fn (BackofficeProduct $product): string => $product->id, $page));

        self::assertCount(\count($summaries), $page);
        foreach ($page as $product) {
            $summary = $summaries[$product->id];
            $row = $product->row;
            self::assertNotNull($row);
            self::assertSame(
                [$summary['publicId'], $summary['status'], $summary['mainCategoryId'], $summary['mainCategoryName'], $summary['variantCount'], $summary['imageKey'], $summary['imageAlt'], $summary['brand'], $summary['publishedAt']?->format('Y-m-d H:i:s.u')],
                [$row->publicId, $row->status, $row->mainCategoryId, $row->mainCategoryName, $row->variantCount, $row->imageKey, $row->imageAlt, $row->brand, $row->publishedAt?->format('Y-m-d H:i:s.u')],
                $product->name,
            );
        }
    }

    public function testTheCountOfAPageBeyondTheLimitIsCappedLikeTheOneOfTheDatabase(): void
    {
        $count = $this->index->count(null, null, null, false, 5);

        self::assertEquals(new BoundedCount(5, true), $count);
        self::assertEquals($this->database->count(null, null, null, false, 5), $count);
        self::assertEquals(new BoundedCount(0, false), $this->index->count('no such product anywhere', null, null, false));
    }

    public function testTheCorpusHasWhatTheEquivalenceIsAbout(): void
    {
        foreach (['ter', 'ŁÓDŹ', '#!#', '0%', 'a.b'] as $term) {
            self::assertGreaterThan(0, $this->database->count($term, null, null)->value, $term);
        }
        foreach ([self::path(self::ROOT), self::path(self::ROOT, self::LEFT, self::LEAF), self::path(self::RIGHT)] as $category) {
            foreach ([null, ProductStatus::Draft, ProductStatus::Published] as $status) {
                self::assertGreaterThan(0, $this->database->count(null, $category, $status)->value, $category->toString());
                self::assertGreaterThan(0, $this->database->count(null, $category, $status, true)->value, 'without images in '.$category->toString());
            }
        }
        self::assertSame(0, $this->database->count(null, self::path(self::EMPTY), null)->value);
        // A product in the root's subtree twice (the main category and an additional one), counted once.
        self::assertSame(
            $this->connection->fetchOne("SELECT count(*) FROM catalog_product p WHERE p.primary_category_id IN ('".self::ROOT."', '".self::LEFT."', '".self::LEAF."') OR EXISTS (SELECT 1 FROM catalog_product_category c WHERE c.product_id = p.id AND c.category_id IN ('".self::ROOT."', '".self::LEFT."', '".self::LEAF."'))"),
            $this->index->count(null, self::path(self::ROOT), null)->value,
        );
        self::assertGreaterThan(30, $this->index->count(null, null, null)->value);
    }

    public function testAnEmptyCategoryAndAPhraseWithoutAHitGiveAnEmptyPage(): void
    {
        self::assertSame([], $this->index->page(null, self::path(self::EMPTY), null, null, ProductSort::Name, 10));
        self::assertSame([], $this->index->page('no such product anywhere', null, null, null, ProductSort::UpdatedAtDescending, 10));
    }

    public function testThePageIsRefusedWithoutALimitAndWithACursorOfAnotherSort(): void
    {
        $cursor = ProductCursor::after($this->database->page(null, null, null, null, ProductSort::Name, 1)[0], ProductSort::Name);

        try {
            $this->index->page(null, null, null, null, ProductSort::Name, 0);
            self::fail('A page of no products is no page.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The page limit must be at least 1.', $e->getMessage());
        }
        try {
            $this->index->page(null, null, null, $cursor, ProductSort::UpdatedAtDescending, 5);
            self::fail('A cursor of another sort is no cursor.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The cursor is of another sort.', $e->getMessage());
        }
    }

    private function assertSamePages(?string $term, ?CategoryPath $category, ?ProductStatus $status, ProductSort $sort, bool $withoutImages, string $where): void
    {
        $after = null;
        $pages = 0;
        do {
            $expected = $this->database->page($term, $category, $status, $after, $sort, self::PAGE + 1, $withoutImages);
            $actual = $this->index->page($term, $category, $status, $after, $sort, self::PAGE + 1, $withoutImages);

            self::assertSame(self::describe($expected), self::describe($actual), \sprintf('page %d by %s of %s', $pages, $sort->value, $where));
            $after = \count($expected) > self::PAGE ? ProductCursor::after($expected[self::PAGE - 1], $sort) : null;
            ++$pages;
        } while (null !== $after && $pages < 60);
    }

    /**
     * @param list<BackofficeProduct> $products
     *
     * @return list<string>
     */
    private static function describe(array $products): array
    {
        return array_map(static fn (BackofficeProduct $p): string => $p->id.'|'.$p->name.'|'.$p->updatedAt->format('Y-m-d H:i:s.uP'), $products);
    }

    private static function path(string ...$ids): CategoryPath
    {
        return CategoryPath::fromString('/'.implode('/', $ids).'/');
    }

    private function seed(): void
    {
        $this->connection->executeStatement("INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES
            ('".self::ROOT."', 'Root', 'root', '/".self::ROOT."/', NULL, 0, 1),
            ('".self::LEFT."', 'Left', 'left', '/".self::ROOT.'/'.self::LEFT."/', '".self::ROOT."', 0, 1),
            ('".self::LEAF."', 'Leaf', 'leaf', '/".self::ROOT.'/'.self::LEFT.'/'.self::LEAF."/', '".self::LEFT."', 0, 1),
            ('".self::RIGHT."', 'Right', 'right', '/".self::RIGHT."/', NULL, 1, 1),
            ('".self::EMPTY."', 'Empty', 'empty', '/".self::EMPTY."/', NULL, 2, 1)");
        // Names the order of the index shares with PostgreSQL: letters of both cases and Polish ones, digits, ASCII punctuation.
        $names = [
            'Termos stalowy', 'TERMOS stalowy', 'termos', 'Termos turystyczny 1 l', 'Łódź kajakowa', 'ŁÓDŹ', 'łóDŹ turystyczna', 'Żółć i źdźbło', 'ŻÓŁW',
            'Zażółć gęślą jaźń', 'Kijki a.b', 'Bidon ab-cd', 'Zestaw #!# 1', 'Zestaw #!# 2', 'Zestaw a_b', 'Zestaw axb', '100% bawełna', 'Plecak \\kółko', 'Plecak zwykły',
            'Namiot QX', 'Namiot qx', 'Bluza er', 'Zestaw 3 w 1', 'Zestaw 3 w 1', 'Czapka *zimowa*', 'Rękawice ?', "Buty 'trail' \"pro\"", 'Kurtka [x] (1)', 'ąęćłńóśźż', 'Ąęćłńóśźż',
        ];
        // Few moments, so the id decides among the products changed at the same time, and one before the epoch of 2000.
        $moments = ['2026-11-01 10:00:00.123456', '2026-11-02 10:00:00', '1999-12-31 23:59:59.999999', '2026-11-03 10:00:00'];
        $number = 0;
        foreach ([1, 2, 3] as $_round) {
            foreach ($names as $name) {
                ++$number;
                $id = \sprintf('00000000-0000-4000-8000-%012d', $number);
                $main = [self::ROOT, self::LEFT, self::LEAF, self::RIGHT][$number % 4];
                $this->connection->executeStatement(
                    "INSERT INTO catalog_product (id, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at)
                     VALUES (?, ?, '', ?, ?::jsonb, ?, 1, '[]'::jsonb, ?, ?)",
                    [$id, $name, 0 === $number % 3 ? 'printed_book' : 'standard', 0 === $number % 5 ? '[]' : '[{"key": "originals/a.jpg", "alt": "a"}]', $main, 0 === $number % 7 ? 'draft' : 'published', $moments[$number % 4].'+00'],
                    array_fill(0, 6, ParameterType::STRING),
                );
                // Every eighth product has a code, every tenth a default variant with a SKU (the others have no variant).
                if (0 === $number % 8) {
                    $this->connection->executeStatement('UPDATE catalog_product SET code = ? WHERE id = ?', ['KOD-'.$number, $id]);
                }
                if (0 === $number % 10) {
                    $this->connection->executeStatement("INSERT INTO catalog_product_variant (id, product_id, position, option_values, sku) VALUES (?, ?, 0, '[]'::jsonb, ?)", [\sprintf('10000000-0000-4000-8000-%012d', $number), $id, 'SKU-'.$number]);
                }
                // Every fourth product is also in the leaf (so twice in the subtree of the root when it is of the root), every sixth in the right category.
                foreach (array_unique(array_filter([0 === $number % 4 ? self::LEAF : null, 0 === $number % 6 ? self::ROOT : null, 0 === $number % 9 ? self::RIGHT : null])) as $additional) {
                    if ($additional !== $main) {
                        $this->connection->executeStatement('INSERT INTO catalog_product_category (product_id, category_id) VALUES (?, ?)', [$id, $additional]);
                    }
                }
            }
        }
        $this->connection->executeStatement('ANALYZE catalog_product');
    }

    /**
     * Every product of the table as a document of the index, the way a rebuild writes it (the snapshots of the database, the
     * builder of the documents), without the offers.
     */
    private function indexEverything(): void
    {
        $source = self::getContainer()->get(ProductSearchSource::class);
        \assert($source instanceof ProductSearchSource);
        $builder = new ProductDocumentBuilder();
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        $after = null;
        $version = 1_000_000;
        do {
            $snapshots = $source->page($after, 50);
            foreach ($snapshots as $snapshot) {
                $indexer->index($builder->build($snapshot, null, ++$version));
                $after = $snapshot->id;
            }
        } while ([] !== $snapshots);
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }
}
