<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Query\ProductSnapshotPage;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ElasticsearchBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Shared\Infrastructure\Export\ExportSnapshotLost;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The snapshots of the product index for the exports (docs/features/csv-transfer/spec.md, E5) on a temporary alias of the
 * real Elasticsearch: a point in time read in pages by `id` with `search_after`, which does not see what is indexed after it
 * was opened, keeps the cursor on the last page and ends the export when the point in time is closed or its index deleted.
 */
final class ElasticsearchProductSnapshotsTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    private const string ROOT = '00000000-0000-4000-8000-0000000000b1';
    private const string LEAF = '00000000-0000-4000-8000-0000000000b2';
    private const string OTHER = '00000000-0000-4000-8000-0000000000b3';

    private Connection $connection;
    private ElasticsearchBackofficeProductSource $snapshots;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->maintenance()->setup();
        $this->connection->executeStatement("INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES
            ('".self::ROOT."', 'Root', 'root', '/".self::ROOT."/', NULL, 0, 1),
            ('".self::LEAF."', 'Leaf', 'leaf', '/".self::ROOT.'/'.self::LEAF."/', '".self::ROOT."', 0, 1),
            ('".self::OTHER."', 'Other', 'other', '/".self::OTHER."/', NULL, 1, 1)");
        // Products 1-9: in the leaf when odd, in the other category when even; drafts when divisible by 3.
        foreach (range(1, 9) as $number) {
            $this->insertProduct($number);
        }
        $this->index(range(1, 9));
        $this->snapshots = new ElasticsearchBackofficeProductSource(self::clientFactory()->create(5.0), $this->alias(), new ProductIndexDefinition(0), $this->connection);
    }

    public function testThePagesHoldTheIdsOfTheMatchingProductsInTheOrderOfTheIdAndTheLastOneKeepsTheCursor(): void
    {
        $pages = $this->walk(null, null, false, 2);

        self::assertSame([self::id(1), self::id(2), self::id(3), self::id(4), self::id(5), self::id(6), self::id(7), self::id(8), self::id(9)], self::ids($pages));
        self::assertGreaterThan(4, \count($pages));
        foreach (\array_slice($pages, 0, -1) as $page) {
            self::assertFalse($page->ended);
        }
        $last = array_last($pages);
        self::assertNotNull($last);
        self::assertTrue($last->ended);
        self::assertNotSame([], $last->cursor, 'the last page keeps the snapshot for the caller to release');
        $this->snapshots->release($last->cursor);
    }

    public function testTheFiltersOfTheListApplyToTheSnapshot(): void
    {
        self::assertSame([self::id(1), self::id(5), self::id(7)], self::ids($this->walk(self::ROOT, ProductStatus::Published, false, 2)), 'the subtree of the root, published');
        self::assertSame([self::id(3), self::id(9)], self::ids($this->walk(self::LEAF, ProductStatus::Draft, false, 10)));
        self::assertSame([self::id(5)], self::ids($this->walk(null, null, true, 10)), 'without images');
        self::assertSame([self::id(4)], self::ids($this->walk(null, null, false, 10, 'Produkt 4')), 'a phrase of the name');
    }

    public function testAProductIndexedAfterTheFirstPageIsNotInTheSnapshotAndAChangedOneIsReadOnce(): void
    {
        $first = $this->snapshots->read(null, null, null, false, null, 3);
        $this->insertProduct(10);
        $this->connection->executeStatement("UPDATE catalog_product SET name = 'Zmieniony' WHERE id = ?", [self::id(8)]);
        $this->index([8, 10]);

        $ids = $first->productIds;
        $cursor = $first->cursor;
        do {
            $page = $this->snapshots->read(null, null, null, false, $cursor, 3);
            $ids = [...$ids, ...$page->productIds];
            $cursor = $page->cursor;
        } while (!$page->ended);

        self::assertSame(array_map(self::id(...), range(1, 9)), $ids);
        $this->snapshots->release($cursor);
    }

    public function testAClosedSnapshotEndsTheExport(): void
    {
        $first = $this->snapshots->read(null, null, null, false, null, 2);
        $this->snapshots->release($first->cursor);

        $this->expectException(ExportSnapshotLost::class);
        $this->snapshots->read(null, null, null, false, $first->cursor, 2);
    }

    public function testASnapshotWhoseIndexWasDeletedEndsTheExport(): void
    {
        $first = $this->snapshots->read(null, null, null, false, null, 2);
        self::esClient()->indices()->delete(['index' => implode(',', $this->aliasTargets())]);

        $this->expectException(ExportSnapshotLost::class);
        try {
            $this->snapshots->read(null, null, null, false, $first->cursor, 2);
        } finally {
            $this->snapshots->release($first->cursor);
        }
    }

    public function testReleasingASnapshotTwiceOrACursorWithoutOneDoesNotFail(): void
    {
        $first = $this->snapshots->read(null, null, null, false, null, 2);

        $this->snapshots->release($first->cursor);
        $this->snapshots->release($first->cursor);
        $this->snapshots->release([]);
        $this->addToAssertionCount(1);
    }

    public function testACursorThatIsNotOneOfAPageIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->snapshots->read(null, null, null, false, ['pit' => 1], 2);
    }

    /**
     * @param positive-int $limit
     *
     * @return list<ProductSnapshotPage>
     */
    private function walk(?string $categoryId, ?ProductStatus $status, bool $withoutImages, int $limit, ?string $term = null): array
    {
        $pages = [];
        $cursor = null;
        do {
            $page = $this->snapshots->read($term, $categoryId, $status, $withoutImages, $cursor, $limit);
            $pages[] = $page;
            $cursor = $page->cursor;
        } while (!$page->ended && \count($pages) < 50);
        $this->snapshots->release($cursor);

        return $pages;
    }

    /**
     * @param list<ProductSnapshotPage> $pages
     *
     * @return list<string>
     */
    private static function ids(array $pages): array
    {
        return array_merge(...array_map(static fn (ProductSnapshotPage $page): array => $page->productIds, $pages));
    }

    private static function id(int $number): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $number);
    }

    private function insertProduct(int $number): void
    {
        $this->connection->executeStatement(
            "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at)
             VALUES (?, ?, ?, '', 'standard', ?::jsonb, ?, 1, '[]'::jsonb, ?, now())",
            [self::id($number), 'p-'.$number, 'Produkt '.$number, 5 === $number ? '[]' : '[{"key": "originals/a.jpg", "alt": "a"}]', 1 === $number % 2 ? self::LEAF : self::OTHER, 0 === $number % 3 ? 'draft' : 'published'],
            array_fill(0, 6, ParameterType::STRING),
        );
    }

    /**
     * @param list<int> $numbers
     */
    private function index(array $numbers): void
    {
        $source = self::getContainer()->get(ProductSearchSource::class);
        \assert($source instanceof ProductSearchSource);
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        foreach ($source->findMany(array_map(self::id(...), $numbers)) as $snapshot) {
            $indexer->index(new ProductDocumentBuilder()->build($snapshot, null, ProductIndexing::version(new \DateTimeImmutable())));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }
}
