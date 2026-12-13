<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Cart\Infrastructure\Catalog\QueryBusProductOfferFacts;
use App\Catalog\Application\Port\ProductRatingSource;
use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalFilterableParameters;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InMemory\FixedCatalogClock;
use Doctrine\ORM\EntityManagerInterface;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * The _source that Elasticsearch stores for the reference product, read back after a single write through the real
 * source of Catalog (its SQL), the real offer of Cart and the real indexer, is the golden document of the current
 * DOCUMENT_VERSION (tests/Unit/Catalog/Search/golden, ProductDocumentVersionTest): a change of the document anywhere on
 * that path, not only in ProductDocumentBuilder or ProductIndexDefinition::source(), takes a new version. Like the golden
 * file, it holds what Elasticsearch stores: the fields the mapping excludes from the _source are not in it; this test
 * reads the tokens of the parameters from the index, ProductIndexDefinitionTest the sort keys and the other tokens.
 */
final class ProductDocumentGoldenTest extends KernelTestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    private const string ROOT = '00000000-0000-4000-8000-000000000001';
    private const string CHILD = '00000000-0000-4000-8000-000000000002';
    private const string LEAF = '00000000-0000-4000-8000-000000000003';
    private const string SIBLING = '00000000-0000-4000-8000-000000000004';
    private const string OTHER_ROOT = '00000000-0000-4000-8000-000000000005';
    private const string PRODUCT = '0198a1f0-0000-7000-8000-000000000001';
    private const string BLACK_42 = '10000000-0000-4000-8000-000000000001';
    private const string BLACK_43 = '10000000-0000-4000-8000-000000000002';
    private const string WHITE_42 = '10000000-0000-4000-8000-000000000003';

    protected function setUp(): void
    {
        $this->maintenance()->setup();
    }

    public function testTheSourceStoredForTheReferenceProductIsTheGoldenDocumentOfTheCurrentVersion(): void
    {
        $this->createReferenceProduct();

        self::assertSame(ReindexOutcome::Indexed, $this->indexing()->reindex(self::PRODUCT));

        $golden = json_decode((string) file_get_contents(\sprintf('%s/../../../Unit/Catalog/Search/golden/product-document-v%d.json', __DIR__, ProductIndexDefinition::DOCUMENT_VERSION)), true, flags: \JSON_THROW_ON_ERROR);
        $stored = self::esClient()->get(['index' => $this->alias(), 'id' => self::PRODUCT]);
        \assert($stored instanceof Elasticsearch);
        $source = $stored->asArray()['_source'] ?? null;
        self::assertIsArray($source);
        // The database numbers the products (public_id), so the number of the golden document stands in for it.
        self::assertSame($this->entityManager()->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [self::PRODUCT]), $source['public_id'] ?? null);
        $source['public_id'] = 42;
        self::assertSame($golden, $source, 'The _source of a search document changed: raise ProductIndexDefinition::DOCUMENT_VERSION (ProductDocumentVersionTest says how).');

        // The tokens of the parameters are not in the _source: the parameters on the list, under the name of the list
        // whatever the case of the product, and no parameter off the list.
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
        $response = self::esClient()->search(['index' => $this->alias(), 'body' => ['size' => 0, 'aggs' => ['attrs' => ['terms' => ['field' => 'attrs']]]]]);
        \assert($response instanceof Elasticsearch);
        $aggregations = $response->asArray()['aggregations'] ?? null;
        self::assertIsArray($aggregations);
        self::assertIsArray($aggregations['attrs'] ?? null);
        $buckets = $aggregations['attrs']['buckets'] ?? null;
        self::assertIsArray($buckets);
        self::assertSame(
            ["Sk\u{142}ad\u{1F}aloes z wod\u{105}", "Zapach\u{1F}Cytryna"],
            array_map(static fn (mixed $bucket): mixed => \is_array($bucket) ? ($bucket['key'] ?? null) : null, $buckets),
        );
    }

    private function createReferenceProduct(): void
    {
        $entityManager = $this->entityManager();
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $root = CategoryFactory::createOne(['id' => self::ROOT, 'name' => 'Kosmetyki']);
        $categories->save($root);
        $child = CategoryFactory::createOne(['id' => self::CHILD, 'name' => 'Do ciała', 'parent' => $root]);
        $categories->save($child);
        $leaf = CategoryFactory::createOne(['id' => self::LEAF, 'name' => 'Żele', 'parent' => $child]);
        $categories->save($leaf);
        $sibling = CategoryFactory::createOne(['id' => self::SIBLING, 'name' => 'Pielęgnacja', 'parent' => $root]);
        $categories->save($sibling);
        $other = CategoryFactory::createOne(['id' => self::OTHER_ROOT, 'name' => 'Promocje']);
        $categories->save($other);

        $product = ProductFactory::createOne([
            'id' => self::PRODUCT,
            'name' => 'Żel do mycia',
            'shortDescription' => 'Delikatny żel',
            'mainCategory' => $leaf,
            'additionalCategories' => [$sibling, $other],
            'brand' => 'Lumi',
            // On the list of filterable parameters: Skład and Zapach (written in another case here); not Kraj produkcji.
            'parameters' => [
                ['name' => 'Skład', 'value' => 'aloes z wodą'],
                ['name' => 'Kraj produkcji', 'value' => 'Polska'],
                ['name' => 'zapach', 'value' => 'Cytryna'],
            ],
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => [
                // The SKUs of two variants out of three; the product has no code, so its document has the code of its id.
                ['id' => self::BLACK_42, 'values' => ['czarne', '42'], 'sku' => 'ZEL-CZ-42'],
                ['id' => self::BLACK_43, 'values' => ['czarne', '43'], 'sku' => 'ZEL-CZ-43'],
                ['id' => self::WHITE_42, 'values' => ['Białe', '42']],
            ],
            // first_published_at of the golden document: 1_762_300_800_000_000 microseconds.
            'createdAt' => new \DateTimeImmutable('@1762300800'),
        ]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable('@1762302400'));
        // updated_at of the golden document: 1_762_302_400_000_000 microseconds, the time of the save above; product_version is 1.
        $entityManager->getConnection()->executeStatement(
            'UPDATE catalog_product SET images = ?::jsonb WHERE id = ?',
            [json_encode([['key' => 'originals/abc.jpg', 'alt' => 'Przód']], \JSON_THROW_ON_ERROR), self::PRODUCT],
        );
        // Bought: priced and in stock; priced but sold out; the third variant has no price.
        VariantPriceRecordFactory::store($entityManager, ['variantId' => self::BLACK_42, 'gross' => 19_900]);
        StockFixture::stock($entityManager->getConnection(), 3, variantId: self::BLACK_42);
        VariantPriceRecordFactory::store($entityManager, ['variantId' => self::BLACK_43, 'gross' => 24_900]);
        StockFixture::stock($entityManager->getConnection(), 0, variantId: self::BLACK_43);
        new DbalFilterableParameters($entityManager->getConnection())->add(['Zapach', 'Skład', 'Pojemność']);
        // Published ratings: two of 5 stars and one of 4, an average of 4.7.
        $entityManager->getConnection()->executeStatement('INSERT INTO review_product_rating (product_id, stars_4, stars_5) VALUES (?, 1, 2)', [self::PRODUCT]);
    }

    private function indexing(): ProductIndexing
    {
        $container = self::getContainer();
        $source = $container->get(ProductSearchSource::class);
        self::assertInstanceOf(ProductSearchSource::class, $source);
        $queryBus = $container->get('query.bus');
        $ratings = $container->get(ProductRatingSource::class);
        self::assertInstanceOf(ProductRatingSource::class, $ratings);
        self::assertInstanceOf(MessageBusInterface::class, $queryBus);

        return new ProductIndexing(
            $source,
            new QueryBusProductOfferFacts($queryBus),
            new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias()),
            new ProductDocumentBuilder(),
            // The version of the golden document: 1_762_400_000_123_456 microseconds.
            new FixedCatalogClock(new \DateTimeImmutable('@1762400000.123456')),
            $ratings,
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
