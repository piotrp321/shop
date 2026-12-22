<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Search\ProductSearchSnapshot;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalProductSearchSource;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\StatementCounter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

final class DbalProductSearchSourceTest extends KernelTestCase
{
    use Factories;

    private ProductSearchSource $source;
    private Connection $connection;
    private DoctrineCategoryRepository $categories;
    private DoctrineProductRepository $products;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $source = $container->get(ProductSearchSource::class);
        self::assertInstanceOf(ProductSearchSource::class, $source);
        $this->source = $source;
        $entityManager = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $this->products = new DoctrineProductRepository($entityManager);
    }

    public function testPagesThroughSevenProductsInThreeThreeOneThenEmpty(): void
    {
        $this->createProducts(7);

        self::assertSame([3, 3, 1, 0], array_map('count', $this->pages(3, 4)));
    }

    public function testPagesThroughSixProductsInThreeThreeThenEmpty(): void
    {
        $this->createProducts(6);

        self::assertSame([3, 3, 0], array_map('count', $this->pages(3, 3)));
    }

    public function testEmptyCatalogGivesAnEmptyList(): void
    {
        self::assertSame([], $this->source->page(null, 10));
    }

    public function testEveryProductAppearsExactlyOnceInAscendingIdOrder(): void
    {
        $expected = $this->createProducts(7);
        sort($expected);

        $ids = [];
        foreach ($this->pages(3, 4) as $page) {
            foreach ($page as $snapshot) {
                $ids[] = $snapshot->id;
            }
        }

        self::assertSame($expected, $ids);
    }

    public function testLimitAppliesToProductsNotToJoinedRows(): void
    {
        $main = $this->savedCategory();
        $additional = [];
        for ($i = 0; $i < 10; ++$i) {
            $additional[] = $this->savedCategory();
        }
        for ($i = 0; $i < 3; ++$i) {
            $this->products->save(ProductFactory::createOne(['mainCategory' => $main, 'additionalCategories' => $additional]), null, null, new \DateTimeImmutable());
        }
        $expectedIds = array_map(static fn (Category $c): string => $c->id()->toString(), $additional);
        sort($expectedIds);

        $page = $this->source->page(null, 2);

        self::assertCount(2, $page);
        foreach ($page as $snapshot) {
            self::assertSame($expectedIds, $snapshot->additionalCategoryIds);
            self::assertCount(11, $snapshot->categoryPaths);
        }
        self::assertCount(1, $this->source->page($page[1]->id, 2));
    }

    public function testSnapshotMatchesWhatWasSaved(): void
    {
        $root = $this->savedCategory();
        $main = $this->savedCategory($root);
        $extraB = $this->savedCategory();
        $extraA = $this->savedCategory($root);
        $product = ProductFactory::createOne([
            'mainCategory' => $main,
            'additionalCategories' => [$extraB, $extraA],
            'imageAlts' => ['front', 'back'],
            'shortDescription' => 'Short text',
        ]);
        $this->products->save($product, null, null, new \DateTimeImmutable());

        $page = $this->source->page(null, 10);

        self::assertCount(1, $page);
        $snapshot = $page[0];
        self::assertSame($product->id()->toString(), $snapshot->id);
        self::assertSame($product->name()->value(), $snapshot->name);
        self::assertSame($this->connection->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$product->id()->toString()]), $snapshot->publicId);
        self::assertSame('Short text', $snapshot->shortDescription);
        self::assertSame($main->id()->toString(), $snapshot->mainCategoryId);

        $additionalIds = [$extraA->id()->toString(), $extraB->id()->toString()];
        sort($additionalIds);
        self::assertSame($additionalIds, $snapshot->additionalCategoryIds);

        // Main category path first, then the additional categories in the order of additionalCategoryIds.
        $pathsById = [
            $main->id()->toString() => [$root->id()->toString(), $main->id()->toString()],
            $extraA->id()->toString() => [$root->id()->toString(), $extraA->id()->toString()],
            $extraB->id()->toString() => [$extraB->id()->toString()],
        ];
        self::assertSame(
            [$pathsById[$main->id()->toString()], ...array_map(static fn (string $id): array => $pathsById[$id], $additionalIds)],
            $snapshot->categoryPaths,
        );

        $firstImage = $product->images()->toList()[0];
        self::assertSame(['key' => $firstImage->key()->toString(), 'alt' => 'front'], $snapshot->mainImage);
    }

    public function testSnapshotCarriesTheUpdateTimeInMicrosecondsAndThePresenceOfImagesOfTheSameRow(): void
    {
        $main = $this->savedCategory();
        $withImages = ProductFactory::createOne(['mainCategory' => $main, 'imageAlts' => ['front']]);
        $without = ProductFactory::createOne(['mainCategory' => $main, 'imageAlts' => []]);
        $this->products->save($withImages, null, null, new \DateTimeImmutable('2026-11-29 12:34:56 UTC'));
        $this->products->save($without, null, null, new \DateTimeImmutable('2026-01-02 03:04:05 UTC'));

        $first = $this->source->find($withImages->id()->toString());
        $second = $this->source->find($without->id()->toString());

        self::assertNotNull($first);
        self::assertNotNull($second);
        // The microseconds since the epoch, exact; the column catalog_product.updated_at has the precision of a second.
        self::assertSame(1_795_955_696_000_000, $first->updatedAt);
        self::assertSame(1_767_323_045_000_000, $second->updatedAt);
        self::assertNotNull($first->mainImage);
        self::assertNull($second->mainImage);
        $page = $this->source->page(null, 10);
        $byId = [];
        foreach ($page as $snapshot) {
            $byId[$snapshot->id] = $snapshot->updatedAt;
        }
        $expected = [$withImages->id()->toString() => 1_795_955_696_000_000, $without->id()->toString() => 1_767_323_045_000_000];
        ksort($byId);
        ksort($expected);
        self::assertSame($expected, $byId);
    }

    public function testSnapshotCarriesTheVersionOfTheProductOfTheSameRowAndItRisesWithEveryWrite(): void
    {
        $main = $this->savedCategory();
        $product = ProductFactory::createOne(['mainCategory' => $main, 'imageAlts' => []]);
        $this->products->save($product, null, null, new \DateTimeImmutable('2026-11-29 12:00:00 UTC'));

        $first = $this->source->find($product->id()->toString());
        self::assertNotNull($first);
        self::assertSame($this->versionInTheDatabase($product->id()->toString()), $first->productVersion);

        // A write from a view always raises the version, also one that changes nothing.
        $this->products->save($product, $first->productVersion, 'staff', new \DateTimeImmutable('2026-11-29 12:00:00 UTC'));
        $second = $this->source->find($product->id()->toString());
        self::assertNotNull($second);
        self::assertSame($first->productVersion + 1, $second->productVersion);
        self::assertSame($this->versionInTheDatabase($product->id()->toString()), $second->productVersion);

        $page = $this->source->page(null, 10);
        self::assertSame($second->productVersion, $page[0]->productVersion);
    }

    public function testSnapshotCarriesTheVariantsWithTheirValuesAndTheCategoryNames(): void
    {
        $sport = $this->savedCategory(name: 'Sport');
        $shoes = $this->savedCategory($sport, 'Buty');
        $running = $this->savedCategory($shoes, 'Biegowe');
        $clothes = $this->savedCategory($sport, 'Odzież');
        $sale = $this->savedCategory(name: 'Wyprzedaż');
        $this->savedCategory($sport, 'Rowery');
        $product = ProductFactory::createOne([
            'mainCategory' => $running,
            'additionalCategories' => [$clothes, $sale],
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => [
                ['id' => '10000000-0000-4000-8000-000000000002', 'values' => ['czarne', '42']],
                ['id' => '10000000-0000-4000-8000-000000000001', 'values' => ['Białe', '43']],
            ],
        ]);
        $this->products->save($product, null, null, new \DateTimeImmutable());

        $snapshot = $this->source->page(null, 10)[0];

        self::assertSame(['Kolor', 'Rozmiar'], $snapshot->variantAxes);
        // In the order of the variants of the product, not of their ids.
        self::assertSame([
            ['id' => '10000000-0000-4000-8000-000000000002', 'values' => ['czarne', '42']],
            ['id' => '10000000-0000-4000-8000-000000000001', 'values' => ['Białe', '43']],
        ], $snapshot->variants);
        // Every category of the product and every ancestor once, in the order of their paths (the collation of the
        // column); a sibling that is neither is not there.
        $names = $snapshot->categoryNames;
        sort($names);
        self::assertSame(['Biegowe', 'Buty', 'Odzież', 'Sport', 'Wyprzedaż'], $names);
        self::assertSame(
            $this->connection->fetchFirstColumn('SELECT name FROM catalog_category WHERE name IN (?, ?, ?, ?, ?) ORDER BY path', $names),
            $snapshot->categoryNames,
        );
        self::assertEquals($snapshot, $this->source->find($product->id()->toString()));
    }

    public function testSnapshotCarriesTheStatusOfEveryProductIncludingDrafts(): void
    {
        $category = $this->savedCategory();
        $published = ProductFactory::createOne(['mainCategory' => $category, 'id' => '0198a1f0-0000-7000-8000-000000000001']);
        $draft = ProductFactory::createOne(['mainCategory' => $category, 'id' => '0198a1f0-0000-7000-8000-000000000002', 'status' => ProductStatus::Draft]);
        $this->products->save($published, null, null, new \DateTimeImmutable());
        $this->products->save($draft, null, null, new \DateTimeImmutable());

        self::assertSame(
            [ProductStatus::Published, ProductStatus::Draft],
            array_map(static fn (ProductSearchSnapshot $s): ProductStatus => $s->status, $this->source->page(null, 10)),
        );
        self::assertSame(ProductStatus::Draft, $this->source->find($draft->id()->toString())?->status);
    }

    public function testTheDefaultVariantHasNoAxesAndNoValues(): void
    {
        $product = ProductFactory::createOne([
            'mainCategory' => $this->savedCategory(name: 'Kosmetyki'),
            'variants' => [['id' => '10000000-0000-4000-8000-000000000001', 'values' => []]],
        ]);
        $this->products->save($product, null, null, new \DateTimeImmutable());

        $snapshot = $this->source->find($product->id()->toString());

        self::assertNotNull($snapshot);
        self::assertSame([], $snapshot->variantAxes);
        self::assertSame([['id' => '10000000-0000-4000-8000-000000000001', 'values' => []]], $snapshot->variants);
        self::assertSame(['Kosmetyki'], $snapshot->categoryNames);
    }

    public function testProductWithoutImagesHasNoMainImage(): void
    {
        $this->products->save(ProductFactory::createOne(['mainCategory' => $this->savedCategory()]), null, null, new \DateTimeImmutable());

        $page = $this->source->page(null, 10);

        self::assertNull($page[0]->mainImage);
        self::assertSame([], $page[0]->additionalCategoryIds);
        self::assertCount(1, $page[0]->categoryPaths);
    }

    public function testRejectsALimitBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->source->page(null, 0);
    }

    public function testRejectsACursorThatIsNotAUuid(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->source->page('abc', 10);
    }

    public function testContinuesAfterTheCursorProductWasDeleted(): void
    {
        $all = $this->createProducts(7);
        sort($all);
        $first = $this->source->page(null, 3);
        $cursor = $first[2]->id;
        $this->connection->executeStatement('DELETE FROM catalog_product WHERE id = ?', [$cursor]);

        $ids = array_map(static fn (ProductSearchSnapshot $s): string => $s->id, $first);
        foreach ($this->pages(3, 4, $cursor) as $page) {
            foreach ($page as $snapshot) {
                $ids[] = $snapshot->id;
            }
        }

        // Nothing is skipped and nothing is repeated: the deleted cursor product was already read.
        self::assertSame($all, $ids);
    }

    public function testRowsInsertedWhilePagingAreSeenOnlyWhenTheirIdIsAboveTheCursor(): void
    {
        // This pins the paging behind a documented limitation of the rebuild (spec "Ograniczenia tej przebudowy"):
        // keyset paging by id cannot see a product inserted below the cursor, only one above it.
        $this->createProducts(6);
        $first = $this->source->page(null, 3);
        $cursor = $first[2]->id;
        $main = $this->savedCategory();
        $below = $this->saveProductWithId('00000000-0000-4000-8000-000000000000', $main);
        $above = $this->saveProductWithId('ffffffff-ffff-4fff-8fff-ffffffffffff', $main);

        $later = [];
        foreach ($this->pages(3, 4, $cursor) as $page) {
            foreach ($page as $snapshot) {
                $later[] = $snapshot->id;
            }
        }

        self::assertContains($above, $later);
        self::assertNotContains($below, $later);
        self::assertCount(4, $later);
    }

    public function testAnUpperCaseCursorGivesTheSameResultAsALowerCaseOne(): void
    {
        $this->createProducts(5);
        $cursor = $this->source->page(null, 2)[1]->id;

        $lower = $this->source->page($cursor, 10);
        $upper = $this->source->page(strtoupper($cursor), 10);

        self::assertCount(3, $lower);
        self::assertEquals($lower, $upper);
        foreach ($upper as $snapshot) {
            self::assertSame(strtolower($snapshot->id), $snapshot->id);
        }
    }

    public function testIssuesTheSameStatementsPerPageRegardlessOfCategoryCount(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $main = $this->savedCategory();
        $additional = [$this->savedCategory(), $this->savedCategory(), $this->savedCategory()];
        for ($i = 0; $i < 5; ++$i) {
            $this->products->save(ProductFactory::createOne(['mainCategory' => $main, 'additionalCategories' => $i % 2 ? $additional : []]), null, null, new \DateTimeImmutable());
        }

        $after = null;
        $perPage = [];
        do {
            $before = $counter->count();
            $page = $this->source->page($after, 2);
            $perPage[] = $counter->count() - $before;
            $after = [] === $page ? null : $page[array_key_last($page)]->id;
        } while (null !== $after);

        // Pages of 2, 2, 1 products (the products, the names of the categories on their paths and the list of
        // filterable parameters) and the final empty page.
        self::assertSame([3, 3, 3, 1], $perPage);
    }

    public function testFindReadsTheSameSnapshotAsThePageWithoutItsNeighbours(): void
    {
        $root = $this->savedCategory();
        $main = $this->savedCategory($root);
        $extra = $this->savedCategory();
        $product = ProductFactory::createOne([
            'mainCategory' => $main,
            'additionalCategories' => [$extra],
            'imageAlts' => ['front'],
        ]);
        $this->products->save($product, null, null, new \DateTimeImmutable());
        $this->createProducts(2);
        $id = $product->id()->toString();

        $expected = array_values(array_filter(
            $this->source->page(null, 10),
            static fn (ProductSearchSnapshot $snapshot): bool => $snapshot->id === $id,
        ));

        self::assertCount(1, $expected);
        self::assertEquals($expected[0], $this->source->find($id));
    }

    public function testFindReturnsNullForAnUnknownProduct(): void
    {
        $this->createProducts(2);

        self::assertNull($this->source->find('00000000-0000-4000-8000-0000000000ff'));
    }

    public function testFindAcceptsAnUpperCaseId(): void
    {
        $id = $this->createProducts(1)[0];

        self::assertSame($id, $this->source->find(strtoupper($id))?->id);
    }

    public function testFindRejectsAnIdThatIsNotAUuid(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->source->find('abc');
    }

    public function testFindIssuesTheStatementsOfTheProductTheCategoryNamesAndTheFilterableParameters(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $id = $this->createProducts(1)[0];

        $before = $counter->count();
        $this->source->find($id);

        self::assertSame(3, $counter->count() - $before);
    }

    public function testFindManyReadsTheSameSnapshotsAsThePageInIdOrder(): void
    {
        $root = $this->savedCategory();
        $main = $this->savedCategory($root);
        $product = ProductFactory::createOne(['mainCategory' => $main, 'additionalCategories' => [$this->savedCategory()], 'imageAlts' => ['front']]);
        $this->products->save($product, null, null, new \DateTimeImmutable());
        $ids = [...$this->createProducts(3), $product->id()->toString()];
        sort($ids);
        $page = $this->source->page(null, 10);

        $chosen = [$ids[3], $ids[0], $ids[2]];

        self::assertEquals([$page[0], $page[2], $page[3]], $this->source->findMany($chosen));
    }

    public function testFindManyAcceptsUpperCaseIdsAndSkipsDuplicatesAndUnknownProducts(): void
    {
        $ids = $this->createProducts(2);
        sort($ids);

        $found = $this->source->findMany([strtoupper($ids[1]), $ids[1], '00000000-0000-4000-8000-0000000000ff', $ids[0]]);

        self::assertSame($ids, array_map(static fn (ProductSearchSnapshot $s): string => $s->id, $found));
    }

    public function testFindManyOfNoIdsIsEmptyWithoutAStatement(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $before = $counter->count();

        self::assertSame([], $this->source->findMany([]));
        self::assertSame(0, $counter->count() - $before);
    }

    public function testFindManyRejectsAnIdThatIsNotAUuid(): void
    {
        $id = $this->createProducts(1)[0];

        $this->expectException(\InvalidArgumentException::class);

        $this->source->findMany([$id, "abc') OR (1=1"]);
    }

    public function testFindManyIssuesTheStatementsOfTheProductsTheCategoryNamesAndTheFilterableParameters(): void
    {
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $ids = $this->createProducts(3);

        $before = $counter->count();
        $this->source->findMany($ids);

        self::assertSame(3, $counter->count() - $before);
    }

    public function testIdsAfterPagesThroughTheSameIdsAsThePage(): void
    {
        $ids = $this->createProducts(5);
        sort($ids);

        self::assertSame(\array_slice($ids, 0, 2), $this->source->idsAfter(null, 2));
        self::assertSame(\array_slice($ids, 2, 2), $this->source->idsAfter(strtoupper($ids[1]), 2));
        self::assertSame([$ids[4]], $this->source->idsAfter($ids[3], 2));
        self::assertSame([], $this->source->idsAfter($ids[4], 2));
    }

    public function testIdsAfterRejectsALimitBelowOneAndACursorThatIsNotAUuid(): void
    {
        foreach ([[null, 0], ['abc', 1]] as [$after, $limit]) {
            try {
                $this->source->idsAfter($after, $limit);
                self::fail('Expected a refusal.');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testIdsAfterReadsOnlyTheKeysOfTheProductTable(): void
    {
        $this->createProducts(2);
        $plan = $this->connection->fetchFirstColumn('EXPLAIN (FORMAT TEXT) '.DbalProductSearchSource::ID_PAGE_SQL, ['after' => '00000000-0000-4000-8000-000000000000', 'limit' => 500]);

        $text = implode("\n", array_map(static fn (mixed $line): string => \is_string($line) ? $line : '', $plan));
        self::assertStringContainsString('catalog_product', $text);
        self::assertStringNotContainsString('catalog_product_variant', $text);
        self::assertStringNotContainsString('catalog_category', $text);
    }

    public function testCursorPageUsesAnIndexConditionOnTheKeyEvenUnderAGenericPlan(): void
    {
        $this->connection->executeStatement('SET plan_cache_mode = force_generic_plan');
        // The test table is tiny, so without this the planner would pick a sequential scan whatever the predicate.
        $this->connection->executeStatement('SET enable_seqscan = off');
        try {
            // $1 is the cursor, $2 the limit; the generic plan is built without knowing either value.
            $sql = str_replace([':after', ':limit'], ['$1', '$2'], DbalProductSearchSource::pageSql(true));
            $this->connection->executeStatement('PREPARE cursor_page (text, int) AS '.$sql);
            try {
                /** @var list<string> $lines */
                $lines = $this->connection->fetchFirstColumn("EXPLAIN EXECUTE cursor_page('00000000-0000-4000-8000-000000000000', 10)");
                $plan = implode("\n", $lines);
            } finally {
                $this->connection->executeStatement('DEALLOCATE cursor_page');
            }
        } finally {
            $this->connection->executeStatement('RESET plan_cache_mode');
            $this->connection->executeStatement('RESET enable_seqscan');
        }

        self::assertMatchesRegularExpression('/Index Cond: .*\bid > /', $plan, $plan);
    }

    public function testMemoryDependsOnThePageSizeNotOnTheCatalogSize(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO catalog_category (id, name, slug, path) VALUES ('00000000-0000-4000-8000-000000000001', 'Root', 'root', '/00000000-0000-4000-8000-000000000001/')",
        );
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO catalog_product (id, name, short_description, primary_category_id, tax_class, images, variant_axes, version, status, updated_at)
                SELECT gen_random_uuid(), 'Bulk product '||n, repeat('x', 200), '00000000-0000-4000-8000-000000000001',
                       'standard', '[{"key": "originals/a.jpg", "alt": "front"}]'::jsonb, '[]'::jsonb, 1, 'published', now()
                FROM generate_series(1, 5000) AS n
                SQL,
        );

        gc_collect_cycles();
        $startUsage = memory_get_usage();
        $peaks = [];
        $count = 0;
        $after = null;
        do {
            // The peak is reset per page so that each page's own allocation is measured, not the earlier high-water mark.
            memory_reset_peak_usage();
            $baseline = memory_get_usage();
            $page = $this->source->page($after, 500);
            $peaks[] = memory_get_peak_usage() - $baseline;
            $count += \count($page);
            $after = [] === $page ? null : $page[array_key_last($page)]->id;
            unset($page);
        } while (null !== $after);

        self::assertSame(5000, $count);
        self::assertCount(11, $peaks);
        // memory_get_usage() does not include the libpq result buffer, so this measures the PHP side of a page only.
        // A page of 500 snapshots and its raw rows measures about 1.3 MB here; 4 MB leaves room for allocator and
        // PDO buffering differences while still failing if a page ever held a large part of the 5000 products.
        self::assertLessThan(4 * 1024 * 1024, max($peaks));
        // The last pages cost no more than the first ones (small slack for allocator noise): nothing accumulates.
        self::assertLessThan(max(\array_slice($peaks, 0, 3)) + 1024 * 1024, max(\array_slice($peaks, -4)));
        self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $startUsage);
    }

    private function versionInTheDatabase(string $id): int
    {
        $version = $this->connection->fetchOne('SELECT version FROM catalog_product WHERE id = ?', [$id]);
        self::assertIsInt($version);

        return $version;
    }

    /**
     * @return list<list<ProductSearchSnapshot>>
     */
    private function pages(int $limit, int $maxPages, ?string $after = null): array
    {
        $pages = [];
        for ($i = 0; $i < $maxPages; ++$i) {
            $page = $this->source->page($after, $limit);
            $pages[] = $page;
            if ([] === $page) {
                break;
            }
            $after = $page[array_key_last($page)]->id;
        }

        return $pages;
    }

    /**
     * @return list<string> ids of the saved products
     */
    private function createProducts(int $count): array
    {
        $main = $this->savedCategory();
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $product = ProductFactory::createOne(['mainCategory' => $main]);
            $this->products->save($product, null, null, new \DateTimeImmutable());
            $ids[] = $product->id()->toString();
        }

        return $ids;
    }

    private function saveProductWithId(string $id, Category $main): string
    {
        $this->products->save(ProductFactory::createOne(['id' => $id, 'mainCategory' => $main]), null, null, new \DateTimeImmutable());

        return $id;
    }

    private function savedCategory(?Category $parent = null, ?string $name = null): Category
    {
        $category = CategoryFactory::createOne(['parent' => $parent, ...(null === $name ? [] : ['name' => $name])]);
        $this->categories->save($category);

        return $category;
    }
}
