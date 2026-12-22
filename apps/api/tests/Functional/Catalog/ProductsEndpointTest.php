<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Catalog\Infrastructure\SystemClock;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductDocumentFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Integration\Catalog\Search\RecordingSearchHttpClient;
use App\Tests\Integration\Catalog\Search\UsesTemporarySearchAlias;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\SwitchableProductSearch;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Runs on a temporary index of the real Elasticsearch (see UsesTemporarySearchAlias).
 * Category tree (saved in the database): ROOT > CHILD > LEAF, and a separate OTHER. UNKNOWN is never saved.
 */
final class ProductsEndpointTest extends WebTestCase
{
    use Factories;
    use UsesTemporarySearchAlias;

    private const string ROOT = '00000000-0000-4000-8000-0000000000a1';
    private const string CHILD = '00000000-0000-4000-8000-0000000000a2';
    private const string LEAF = '00000000-0000-4000-8000-0000000000a3';
    private const string CHILD_B = '00000000-0000-4000-8000-0000000000a5';
    private const string OTHER = '00000000-0000-4000-8000-0000000000b1';
    private const string EMPTY_CATEGORY = '00000000-0000-4000-8000-0000000000c1';
    private const string UNKNOWN = '00000000-0000-4000-8000-0000000000ff';
    private const string IMAGE_KEY = 'originals/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef.jpg';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // The container must survive between requests, the replaced search service lives in it.
        $this->client->disableReboot();
        $this->maintenance()->setup();
        $this->searchService()->use(new ElasticsearchProductSearch(self::clientFactory()->create(2.0), $this->alias()));
        $root = $this->saveCategory(self::ROOT, null, 'Bieganie', 'bieganie');
        $child = $this->saveCategory(self::CHILD, $root, 'Buty', 'buty');
        $this->saveCategory(self::LEAF, $child, 'Szosowe', 'szosowe');
        $this->saveCategory(self::CHILD_B, $root, 'Akcesoria', 'akcesoria');
        // After "Bieganie" in the order of the roots, which is by name.
        $this->saveCategory(self::OTHER, null, 'Rower', 'rower');
    }

    public function testResponseHasTheDocumentedShape(): void
    {
        $this->index(
            $this->document('Buty', self::LEAF, [self::ROOT, self::CHILD, self::LEAF], ['key' => self::IMAGE_KEY, 'alt' => 'Biegaczka na leśnej ścieżce']),
            $this->document('Czapka', self::OTHER, [self::OTHER]),
        );

        $body = $this->get('/api/v1/products');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(['items', 'page', 'perPage', 'total', 'pageCount'], array_keys($body));
        self::assertSame(1, $body['page']);
        self::assertSame(24, $body['perPage']);
        self::assertSame(2, $body['total']);
        self::assertSame(1, $body['pageCount']);

        $items = $this->items($body);
        self::assertSame(['Buty', 'Czapka'], array_column($items, 'name'));
        self::assertSame(['id', 'publicId', 'name', 'slug', 'shortDescription', 'image', 'rating'], array_keys($items[0]));
        // A product without published reviews has no rating.
        self::assertNull($items[0]['rating']);
        // The slug is worked out from the name, the number comes from the document.
        self::assertSame(['buty', crc32('Buty')], [$items[0]['slug'], $items[0]['publicId']]);
        self::assertNull($items[1]['image']);
        $this->assertKeysMatchSchema($body, 'ProductPage');
        $this->assertKeysMatchSchema($items[0], 'ProductListItem');
        $this->assertKeysMatchSchema($items[1], 'ProductListItem');

        $image = $items[0]['image'];
        self::assertIsArray($image);
        self::assertSame(['alt', 'size', 'aspectRatio', 'variants'], array_keys($image));
        $this->assertKeysMatchSchema($image, 'ProductImage');
        self::assertSame('Biegaczka na leśnej ścieżce', $image['alt']);
        self::assertSame('listing', $image['size']);
        self::assertSame('1:1', $image['aspectRatio']);
        self::assertIsArray($image['variants']);
        self::assertSame(['webp'], array_keys($image['variants']));
        self::assertIsArray($image['variants']['webp']);
        self::assertSame([256, 384, 512, 768], array_column($image['variants']['webp'], 'width'));
        $imgproxy = $_SERVER['IMGPROXY_PUBLIC_URL'] ?? getenv('IMGPROXY_PUBLIC_URL');
        self::assertIsString($imgproxy);
        foreach (array_column($image['variants']['webp'], 'url') as $url) {
            self::assertIsString($url);
            self::assertStringStartsWith(rtrim($imgproxy, '/').'/', $url);
            self::assertStringEndsWith('.webp', $url);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherNotationsOfTheRootCategory(): iterable
    {
        yield from InputValues::equivalentUuidForms(self::ROOT);
    }

    #[DataProvider('otherNotationsOfTheRootCategory')]
    public function testCategoryFilterGivesTheSameResultForAnotherNotationOfTheUuid(string $notation): void
    {
        $this->index(
            $this->document('Child', self::CHILD, [self::ROOT, self::CHILD]),
            $this->document('Leaf', self::LEAF, [self::ROOT, self::CHILD, self::LEAF]),
            $this->document('Bidon', self::CHILD_B, [self::ROOT, self::CHILD_B]),
            $this->document('Other', self::OTHER, [self::OTHER]),
        );

        $lower = $this->get('/api/v1/products?category='.self::ROOT);
        $other = $this->get('/api/v1/products?category='.$notation);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(3, $lower['total']);
        self::assertSame($lower, $other);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherNotationsOfAnUnknownCategory(): iterable
    {
        yield from InputValues::equivalentUuidForms(self::UNKNOWN);
    }

    #[DataProvider('otherNotationsOfAnUnknownCategory')]
    public function testAnUnknownCategoryInAnotherNotationIsNotFound(string $notation): void
    {
        $this->get('/api/v1/products?category='.$notation);

        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownCategoryGivesProblemDetailsNotFound(): void
    {
        $this->index($this->document('Buty', self::LEAF, [self::LEAF]));

        $problem = $this->get('/api/v1/products?category='.self::UNKNOWN);

        self::assertResponseStatusCodeSame(404);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(404, $problem['status']);
        self::assertSame('Kategoria nie istnieje.', $problem['detail']);
        self::assertStringNotContainsString(self::UNKNOWN, (string) $this->client->getResponse()->getContent());
    }

    public function testExistingCategoryWithoutProductsGivesAnEmptyList(): void
    {
        $this->index($this->document('Buty', self::LEAF, [self::LEAF]));
        $this->saveCategory(self::EMPTY_CATEGORY);

        $body = $this->get('/api/v1/products?category='.self::EMPTY_CATEGORY);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $body['items']);
        self::assertSame(0, $body['total']);
        self::assertSame(0, $body['pageCount']);
    }

    public function testPaginates(): void
    {
        $this->index($this->document('A', self::LEAF, [self::LEAF]), $this->document('B', self::LEAF, [self::LEAF]), $this->document('C', self::LEAF, [self::LEAF]));

        $body = $this->get('/api/v1/products?page=2&perPage=2');

        self::assertSame(['C'], array_column($this->items($body), 'name'));
        self::assertSame(2, $body['page']);
        self::assertSame(2, $body['perPage']);
        self::assertSame(3, $body['total']);
        self::assertSame(2, $body['pageCount']);
    }

    public function testAPageWithoutTheCountHasNullTotalsAndTheFacetsCarryThem(): void
    {
        $this->index($this->document('A', self::LEAF, [self::LEAF]), $this->document('B', self::LEAF, [self::LEAF]), $this->document('C', self::LEAF, [self::LEAF]));

        $body = $this->get('/api/v1/products?page=2&perPage=2&count=false');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['C'], array_column($this->items($body), 'name'));
        self::assertNull($body['total']);
        self::assertNull($body['pageCount']);
        $this->assertKeysMatchSchema($body, 'ProductPage');
        // A page past the end is empty, as with the count.
        self::assertSame([], $this->items($this->get('/api/v1/products?page=9&count=false')));

        $facets = self::object($this->get($this->facetsUrl([])));
        self::assertSame([3, 3], [$facets['total'], $facets['reachable']]);
    }

    public function testOnlyFalseIsAcceptedAsTheCount(): void
    {
        $this->get('/api/v1/products?count=true');

        self::assertResponseStatusCodeSame(400);
    }

    public function testBrandsAndParametersNarrowTheListAndAnyBrandOrValueOfANameCounts(): void
    {
        $this->index(
            $this->tagged('Kurtka Nike skóra', 'Nike', ['Materiał' => 'skóra', 'Kraj' => 'Polska']),
            $this->tagged('Kurtka Adidas nylon', 'Adidas', ['Materiał' => 'nylon', 'Kraj' => 'Niemcy']),
            $this->tagged('Kurtka Puma len', 'Puma', ['Materiał' => 'len']),
        );

        $brands = $this->get('/api/v1/products?brand=Nike&brand=Adidas');
        $parameters = $this->get('/api/v1/products?parameter='.rawurlencode('Materiał:skóra').'&parameter='.rawurlencode('Materiał:len'));
        $both = $this->get('/api/v1/products?brand=Puma&parameter='.rawurlencode('Materiał:len').'&parameter='.rawurlencode('Kraj:Polska'));

        self::assertSame(['Kurtka Adidas nylon', 'Kurtka Nike skóra'], $this->sortedNames($brands));
        self::assertSame(['Kurtka Nike skóra', 'Kurtka Puma len'], $this->sortedNames($parameters));
        self::assertSame([], $this->sortedNames($both));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBrandsAndParameters(): iterable
    {
        yield 'brand of 61 characters' => ['brand='.str_repeat('a', 61), 'brand'];
        yield 'empty brand' => ['brand=', 'brand'];
        yield 'brand in the bracket form' => ['brand%5B%5D=Nike', 'brand'];
        yield 'more than 20 brands' => [implode('&', array_map(static fn (int $n): string => 'brand=Marka'.$n, range(1, 21))), 'brand'];
        yield 'parameter without a colon' => ['parameter=Materia%C5%82', 'parameter'];
        yield 'parameter with an empty value' => ['parameter=Materia%C5%82%3A', 'parameter'];
        yield 'parameter name over 60 characters' => ['parameter='.str_repeat('a', 61).'%3Ax', 'parameter'];
        yield 'parameter value over 200 characters' => ['parameter=N%3A'.str_repeat('a', 201), 'parameter'];
        yield 'parameters of 6 names' => [implode('&', array_map(static fn (int $n): string => 'parameter=N'.$n.'%3Ax', range(1, 6))), 'parameter'];
    }

    #[DataProvider('invalidBrandsAndParameters')]
    public function testAnInvalidBrandOrParameterIsA400WithAPolishViolationOnTheListAndOnTheFacets(string $query, string $property): void
    {
        foreach (['/api/v1/products?', '/api/v1/product-facets?'] as $path) {
            $problem = $this->get($path.$query);

            self::assertResponseStatusCodeSame(400);
            self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
            self::assertSame([$property], $this->violationPaths($problem));
            self::assertIsArray($problem['violations']);
            $violation = $problem['violations'][0];
            self::assertIsArray($violation);
            self::assertIsString($violation['title']);
            self::assertMatchesRegularExpression('/[ąćęłńóśźż]|Można|Podaj|ma od|musi/u', $violation['title'], 'The message is in Polish.');
            $this->assertNotStored();
        }
    }

    public function testFacetsHaveTheDocumentedShapeAndCounts(): void
    {
        $this->index(...$this->shoes());

        $facets = self::object($this->get($this->facetsUrl(['option' => ['Kolor:czarne']])));

        self::assertSame(['categories', 'options', 'price', 'availableCount', 'total', 'reachable', 'brands', 'parameters'], array_keys($facets));
        $this->assertKeysMatchSchema($facets, 'ProductFacets');
        self::assertSame(
            [['axis' => 'Kolor', 'values' => [['value' => 'czarne', 'count' => 3], ['value' => 'białe', 'count' => 2]]], ['axis' => 'Rozmiar', 'values' => [['value' => '42', 'count' => 2], ['value' => '43', 'count' => 1]]]],
            $facets['options'],
        );
        $axis = self::object(self::list($facets['options'])[0]);
        $this->assertKeysMatchSchema($axis, 'OptionFacet');
        $this->assertKeysMatchSchema(self::object(self::list($axis['values'])[0]), 'OptionValue');
        self::assertSame(['min' => 10000, 'max' => 15000], $facets['price']);
        $this->assertKeysMatchSchema(self::object($facets['price']), 'PriceRange');
        self::assertSame(2, $facets['availableCount']);
        self::assertSame([3, 3], [$facets['total'], $facets['reachable']]);
        self::assertSame([], $facets['brands']);
        self::assertSame([], $facets['parameters']);
    }

    public function testFacetsListTheBrandsAndTheParametersWithTheirCounts(): void
    {
        $this->index(
            $this->tagged('Kurtka Nike skóra', 'Nike', ['Materiał' => 'skóra', 'Kraj' => 'Polska']),
            $this->tagged('Kurtka Adidas nylon', 'Adidas', ['Materiał' => 'nylon', 'Kraj' => 'Polska']),
            $this->tagged('Kurtka Nike len', 'Nike', ['Materiał' => 'len']),
        );

        $facets = self::object($this->get($this->facetsUrl(['brand' => ['Nike'], 'parameter' => ['Kraj:Polska']])));

        // The brands without their own condition (every brand made in Poland); the parameters without their own, with
        // the brand Nike: Kraj has the one Nike jacket made in Poland, Materiał the leather one (the country holds).
        self::assertSame([['value' => 'Adidas', 'count' => 1], ['value' => 'Nike', 'count' => 1]], $facets['brands']);
        $this->assertKeysMatchSchema(self::object(self::list($facets['brands'])[0]), 'OptionValue');
        $parameters = self::list($facets['parameters']);
        self::assertSame(['Kraj', 'Materiał'], array_column($parameters, 'name'));
        $this->assertKeysMatchSchema(self::object($parameters[0]), 'ParameterFacet');
        self::assertSame([['value' => 'Polska', 'count' => 1]], self::object($parameters[0])['values']);
        self::assertSame([['value' => 'skóra', 'count' => 1]], self::object($parameters[1])['values']);
    }

    public function testCategoryFacetListsTheChildrenOfTheFilterCategoryInTreeOrder(): void
    {
        $this->index(
            $this->document('Szosowe', self::LEAF, [self::ROOT, self::CHILD, self::LEAF]),
            $this->document('Trailowe', self::CHILD, [self::ROOT, self::CHILD]),
            $this->document('Bidon', self::CHILD_B, [self::ROOT, self::CHILD_B]),
            $this->document('Czapka', self::OTHER, [self::OTHER]),
        );

        $categories = self::list(self::object($this->get('/api/v1/product-facets?category='.self::ROOT))['categories']);

        self::assertSame(
            [
                ['id' => self::CHILD_B, 'name' => 'Akcesoria', 'slug' => 'akcesoria', 'path' => 'bieganie/akcesoria', 'count' => 1],
                ['id' => self::CHILD, 'name' => 'Buty', 'slug' => 'buty', 'path' => 'bieganie/buty', 'count' => 2],
            ],
            $categories,
        );
        $this->assertKeysMatchSchema(self::object($categories[0]), 'CategoryFacet');

        // Without a filter the top-level categories are counted: Bieganie has 3 products, the other root 1.
        $roots = self::list(self::object($this->get('/api/v1/product-facets'))['categories']);
        self::assertSame(['bieganie', 'bieganie'], [self::object($roots[0])['slug'], self::object($roots[0])['path']]);
        self::assertSame([3], [self::object($roots[0])['count']]);

        self::assertSame([], self::object($this->get('/api/v1/product-facets?category='.self::LEAF))['categories']);
    }

    public function testFacetsAreNotFoundForAnUnknownCategoryAndTheIdOfAnotherNotationIsTheSame(): void
    {
        $this->index($this->document('Buty', self::LEAF, [self::ROOT, self::CHILD, self::LEAF]));

        $problem = $this->get('/api/v1/product-facets?category='.self::UNKNOWN);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Kategoria nie istnieje.', $problem['detail']);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertNotStored();
        self::assertSame(
            $this->get('/api/v1/product-facets?category='.self::ROOT),
            $this->get('/api/v1/product-facets?category='.strtoupper(self::ROOT)),
        );
    }

    public function testFacetsAreCachedForAMinuteAndTaggedWithTheCatalogAndTheCategory(): void
    {
        $this->index(...$this->shoes());

        $this->get('/api/v1/product-facets?category='.self::CHILD);

        self::assertResponseStatusCodeSame(200);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('max-age=60, public', $headers->get('Cache-Control'));
        self::assertSame('catalog '.CacheTags::category(self::CHILD), $headers->get('xkey'));

        $this->get('/api/v1/product-facets');

        self::assertSame('catalog', $this->client->getResponse()->headers->get('xkey'));
    }

    public function testFacetsAnswerWithoutAToken(): void
    {
        $this->get('/api/v1/product-facets');

        self::assertResponseStatusCodeSame(200);
    }

    public function testUnavailableSearchFailsTheFacetsAsTheList(): void
    {
        $this->searchService()->use($this->failingSearch(new SearchUnavailable('Elasticsearch at http://elasticsearch:9200 refused the connection.')));

        $problem = $this->get('/api/v1/product-facets');

        self::assertResponseStatusCodeSame(503);
        self::assertSame(503, $problem['status']);
        self::assertStringNotContainsString('elasticsearch', strtolower((string) $this->client->getResponse()->getContent()));
        $this->assertNotStored();
    }

    public function testSuggestionsListProductsAndCategoriesOfThePhrase(): void
    {
        $this->index(
            $this->document('Buty szosowe', self::LEAF, [self::ROOT, self::CHILD, self::LEAF]),
            $this->tagged('Czapka', 'Butex', []),
            $this->document('Rower', self::OTHER, [self::OTHER]),
        );

        $body = $this->get('/api/v1/search-suggestions?q=but');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['products', 'categories'], array_keys($body));
        $this->assertKeysMatchSchema($body, 'SearchSuggestions');
        $products = self::list($body['products']);
        self::assertEqualsCanonicalizing(['Buty szosowe', 'Czapka'], array_column($products, 'name'));
        $this->assertKeysMatchSchema(self::object($products[0]), 'SuggestedProduct');
        $categories = self::list($body['categories']);
        self::assertSame([['id' => self::CHILD, 'name' => 'Buty', 'slug' => 'buty', 'path' => 'bieganie/buty']], $categories);
        $this->assertKeysMatchSchema(self::object($categories[0]), 'SuggestedCategory');
        $headers = $this->client->getResponse()->headers;
        self::assertSame('max-age=60, public', $headers->get('Cache-Control'));
        self::assertSame('catalog', $headers->get('xkey'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSuggestionQueries(): iterable
    {
        yield 'without a query string' => [''];
        yield 'with another key only' => ['x=1'];
        yield 'one character' => ['q=a'];
        yield 'blank' => ['q=%20%20%20'];
        yield 'over 100 characters' => ['q='.str_repeat('a', 101)];
        yield 'a control character' => ['q=bu%00ty'];
    }

    #[DataProvider('invalidSuggestionQueries')]
    public function testAMissingOrInvalidPhraseOfTheSuggestionsIsA400(string $query): void
    {
        $problem = $this->get('/api/v1/search-suggestions?'.$query);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['q'], $this->violationPaths($problem));
        $this->assertNotStored();
    }

    public function testSimilarProductsAreThoseOfTheSameCategoryAndPrice(): void
    {
        $this->index(
            $this->priced('Wzorzec', self::LEAF, 10000, '00000000-0000-4000-8000-000000000a01'),
            $this->priced('Podobny', self::LEAF, 12000, '00000000-0000-4000-8000-000000000a02'),
            $this->priced('Za drogi', self::LEAF, 90000, '00000000-0000-4000-8000-000000000a03'),
            $this->priced('Inna kategoria', self::OTHER, 10000, '00000000-0000-4000-8000-000000000a04'),
        );
        $number = $this->saveProduct('00000000-0000-4000-8000-000000000a01', ProductStatus::Published);

        $body = $this->get('/api/v1/products/'.$number.'/similar');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items'], array_keys($body));
        $this->assertKeysMatchSchema($body, 'SimilarProducts');
        self::assertSame(['Podobny'], array_column($this->items($body), 'name'));
        $this->assertKeysMatchSchema($this->items($body)[0], 'ProductListItem');
        $headers = $this->client->getResponse()->headers;
        self::assertSame('max-age=60, public', $headers->get('Cache-Control'));
        self::assertSame('catalog product-00000000-0000-4000-8000-000000000a02', $headers->get('xkey'));
    }

    public function testSimilarProductsOfAnUnknownProductOrADraftAreEmptyAndAnAddressThatIsNoNumberIsNotFound(): void
    {
        $this->index($this->priced('Podobny', self::LEAF, 12000, '00000000-0000-4000-8000-000000000a02'));
        $draft = $this->saveProduct('00000000-0000-4000-8000-000000000a01', ProductStatus::Draft);

        // The second is above the last number a product can have.
        // The publication of the product drops the empty list with its page; a number no product can have has no page.
        foreach ([[(string) $draft, 'catalog '.CacheTags::productPage((int) $draft)], ['9007199254740991', 'catalog '.CacheTags::productPage(9007199254740991)], ['9999999999999999', 'catalog']] as [$number, $xkey]) {
            $body = $this->get('/api/v1/products/'.$number.'/similar');

            self::assertResponseStatusCodeSame(200);
            self::assertSame(['items' => []], $body);
            self::assertSame($xkey, $this->client->getResponse()->headers->get('xkey'));
        }

        foreach (['abc', '01', '00000000-0000-4000-8000-000000000a02'] as $address) {
            $this->get('/api/v1/products/'.$address.'/similar');

            self::assertResponseStatusCodeSame(404);
        }
    }

    /**
     * Saves a product in the database, which gives it its public number.
     */
    private function saveProduct(string $id, ProductStatus $status): int
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = $this->saveCategory('00000000-0000-4000-8000-0000000000d1', null, 'Namioty', 'namioty');
        $product = ProductFactory::createOne(['id' => $id, 'mainCategory' => $category, 'status' => $status]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        $number = $entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$id]);
        self::assertIsInt($number);

        return $number;
    }

    public function testSearchResponsesKeepTheCacheHeaders(): void
    {
        $this->index(...$this->shoes());

        $body = $this->get($this->url(['q' => 'buty', 'option' => ['Kolor:czarne'], 'available' => true, 'sort' => 'price_desc', 'priceMin' => 0]));

        self::assertResponseStatusCodeSame(200);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('max-age=60, public', $headers->get('Cache-Control'));
        [$first, $second] = array_column($this->items($body), 'id');
        self::assertIsString($first);
        self::assertIsString($second);
        self::assertSame('catalog product-'.strtolower($first).' product-'.strtolower($second), $headers->get('xkey'));
    }

    public function testViolationsOfTheParametersStopTheRequestBeforeTheOptionsAreValidated(): void
    {
        $problem = $this->get('/api/v1/products?option=Kolor&priceMin=-1');

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['priceMin'], $this->violationPaths($problem));

        $problem = $this->get('/api/v1/products?option=Kolor');

        self::assertResponseStatusCodeSame(400);
        self::assertSame(['option'], $this->violationPaths($problem));
    }

    /**
     * @param array<mixed> $problem
     *
     * @return list<string>
     */
    private function violationPaths(array $problem): array
    {
        self::assertIsArray($problem['violations']);
        $paths = [];
        foreach ($problem['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['propertyPath']);
            $paths[] = $violation['propertyPath'];
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $value): array
    {
        self::assertIsArray($value);
        self::assertFalse(array_is_list($value) && [] !== $value, 'A JSON object was expected.');

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);
        self::assertTrue(array_is_list($value), 'A JSON list was expected.');

        return $value;
    }

    /**
     * The query string the way the generated client (openapi-fetch) builds it: an array is a repeated key without
     * `[]`, a value is percent-encoded like encodeURIComponent, `true` is `true`.
     *
     * @param array<string, scalar|list<string>> $parameters
     */
    private function url(array $parameters): string
    {
        $pairs = [];
        foreach ($parameters as $name => $value) {
            foreach (\is_array($value) ? $value : [$value] as $item) {
                $pairs[] = rawurlencode($name).'='.rawurlencode(true === $item ? 'true' : (string) $item);
            }
        }

        return '/api/v1/products?'.implode('&', $pairs);
    }

    /**
     * @param array<string, string> $options axis => value
     */
    private function variant(array $options, ?int $gross, bool $purchasable): VariantDocument
    {
        $axes = array_map(strval(...), array_keys($options));

        return new VariantDocument($gross, $purchasable, array_map(static fn (string $axis, string $value): string => $axis.VariantDocument::OPTION_SEPARATOR.$value, $axes, $options));
    }

    /**
     * @param list<VariantDocument> $variants
     * @param list<string>          $categories  the ancestors of the product's category, the category last
     * @param int|null              $publishedAt the first publication in seconds since the epoch
     */
    private function shoe(string $name, array $variants, string $description = 'Opis', array $categories = [self::ROOT, self::CHILD], ProductStatus $status = ProductStatus::Published, ?int $publishedAt = null): ProductDocument
    {
        $fromGross = null;
        foreach ($variants as $variant) {
            if ($variant->purchasable && null !== $variant->gross) {
                $fromGross = min($fromGross ?? $variant->gross, $variant->gross);
            }
        }

        return ProductDocumentFactory::createOne([
            'name' => $name,
            'shortDescription' => $description,
            'mainCategoryId' => end($categories),
            'categoryIds' => [end($categories)],
            'categoryAncestorIds' => $categories,
            'variants' => $variants,
            'fromGross' => $fromGross,
            'status' => $status,
            'publishedAt' => null === $publishedAt ? null : $publishedAt * 1_000_000,
        ]);
    }

    /**
     * A: black 42 buyable 100 zł, white 43 buyable 120 zł; B: black 43 buyable 150 zł, white 42 not buyable 90 zł;
     * C: black 42 not buyable 200 zł.
     *
     * @return list<ProductDocument>
     */
    private function shoes(): array
    {
        return [
            $this->shoe('Buty A', [$this->variant(['Kolor' => 'czarne', 'Rozmiar' => '42'], 10000, true), $this->variant(['Kolor' => 'białe', 'Rozmiar' => '43'], 12000, true)]),
            $this->shoe('Buty B', [$this->variant(['Kolor' => 'czarne', 'Rozmiar' => '43'], 15000, true), $this->variant(['Kolor' => 'białe', 'Rozmiar' => '42'], 9000, false)]),
            $this->shoe('Buty C', [$this->variant(['Kolor' => 'czarne', 'Rozmiar' => '42'], 20000, false)]),
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'category is not a UUID' => ['category=abc', 'category'];
        yield 'q is 101 characters' => ['q='.str_repeat('a', 101), 'q'];
        yield 'option value over 40 characters' => ['option=Kolor%3A'.str_repeat('a', 41), 'option'];
        yield 'priceMin above priceMax' => ['priceMin=200&priceMax=100', 'priceMin'];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidParametersGiveProblemDetailsWithViolations(string $query, string $property): void
    {
        $this->index($this->document('Buty', self::LEAF, [self::LEAF]));

        $problem = $this->get('/api/v1/products?'.$query);

        self::assertResponseStatusCodeSame(400);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(400, $problem['status']);
        self::assertIsArray($problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame($property, $violation['propertyPath']);
        self::assertIsString($violation['title']);
        $value = explode('=', explode('&', $query)[0], 2)[1];
        $submitted = rawurldecode($value);
        if (\strlen($submitted) >= 3) {
            self::assertStringNotContainsString($submitted, (string) $this->client->getResponse()->getContent());
        }
        $this->assertNotStored();
    }

    public function testResponseIsPubliclyCachedAndVariesOnOrigin(): void
    {
        $this->get('/api/v1/products');

        $headers = $this->client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('public'));
        self::assertSame('60', $headers->getCacheControlDirective('max-age'));
        self::assertStringContainsString('Origin', (string) $headers->get('Vary'));
        self::assertSame('max-age=60, public', $headers->get('Cache-Control'));
    }

    public function testResponseIsTaggedWithTheCatalogAndEveryProductOfThePage(): void
    {
        $this->index(
            $this->document('Buty', self::LEAF, [self::LEAF]),
            $this->document('Czapka', self::OTHER, [self::OTHER]),
            $this->document('Kask', self::OTHER, [self::OTHER]),
        );

        $body = $this->get('/api/v1/products?perPage=2');

        self::assertResponseStatusCodeSame(200);
        [$first, $second] = array_column($this->items($body), 'id');
        self::assertIsString($first);
        self::assertIsString($second);
        self::assertSame(
            'catalog product-'.strtolower($first).' product-'.strtolower($second),
            $this->client->getResponse()->headers->get('xkey'),
        );
        self::assertSame('max-age=60, public', $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAnEmptyPageOfACategoryIsTaggedWithTheCatalogAndTheCategoryOnly(): void
    {
        $this->get('/api/v1/products?category='.self::OTHER);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('catalog '.CacheTags::category(self::OTHER), $this->client->getResponse()->headers->get('xkey'));
    }

    public function testUnavailableSearchGivesProblemDetailsWithoutTechnicalDetails(): void
    {
        $this->searchService()->use($this->failingSearch(new SearchUnavailable('Elasticsearch at http://elasticsearch:9200 refused the connection.')));

        $problem = $this->get('/api/v1/products');

        self::assertResponseStatusCodeSame(503);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(503, $problem['status']);
        self::assertSame('Service Unavailable', $problem['title']);
        // The detail is the message for the client (spec overload-protection, R2), never the failure of the index.
        self::assertSame('Lista produktów jest chwilowo niedostępna. Spróbuj ponownie za chwilę.', $problem['detail'] ?? null);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('elasticsearch', strtolower($content));
        self::assertStringNotContainsString('refused', $content);
        $this->assertNotStored();
    }

    public function testPermanentSearchFailureIsAnOpaque500(): void
    {
        $this->searchService()->use($this->failingSearch(new SearchIndexError('The alias products is missing.')));

        $problem = $this->get('/api/v1/products');

        self::assertResponseStatusCodeSame(500);
        self::assertArrayNotHasKey('detail', $problem);
        self::assertStringNotContainsString('alias', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function failedPartsOfTheSearch(): iterable
    {
        yield 'facets rejected' => [429, 'es_rejected_execution_exception', 503];
        yield 'facets refused' => [400, 'search_phase_execution_exception', 500];
    }

    /**
     * One part of the multi search of the listing fails (the facets of the listing without conditions): the whole
     * listing fails, never a page with some facets missing.
     */
    #[DataProvider('failedPartsOfTheSearch')]
    public function testAFailedPartOfTheSearchFailsTheWholeListing(int $status, string $type, int $expected): void
    {
        $this->index(...$this->shoes());
        $http = new RecordingSearchHttpClient(self::clientFactory()->httpClient(2.0), ['request' => 1, 'part' => 1, 'status' => $status, 'type' => $type]);
        $this->searchService()->use(new ElasticsearchProductSearch(self::clientFactory()->createWith($http), $this->alias()));

        $problem = $this->get('/api/v1/products');

        self::assertResponseStatusCodeSame($expected);
        self::assertArrayNotHasKey('facets', $problem);
        if (503 === $expected) {
            self::assertSame('Lista produktów jest chwilowo niedostępna. Spróbuj ponownie za chwilę.', $problem['detail'] ?? null);
        } else {
            self::assertArrayNotHasKey('detail', $problem);
        }
        self::assertStringNotContainsString('injected', (string) $this->client->getResponse()->getContent());
        if (503 === $expected) {
            $this->assertNotStored();
        } else {
            // A 500 is never public and carries no cache tags (no-store is the rule of 400, 401 and 503 only).
            self::assertStringNotContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'));
            self::assertFalse($this->client->getResponse()->headers->has('xkey'));
        }
    }

    public function testExportedSpecificationDescribesTheEndpoint(): void
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);

        self::assertArrayHasKey('/api/v1/products', $spec['paths']);
        self::assertArrayNotHasKey('/health', $spec['paths']);
        self::assertSame([], array_filter(array_keys($spec['paths']), static fn (string $path): bool => str_starts_with($path, '/api/v1/admin')));
        $path = $spec['paths']['/api/v1/products'];
        self::assertIsArray($path);
        $operation = $path['get'];
        self::assertIsArray($operation);
        self::assertIsArray($operation['responses']);
        self::assertEqualsCanonicalizing(['200', '400', '401', '404', '503'], array_keys($operation['responses']));
        foreach (['400', '401', '404', '503'] as $status) {
            $response = $operation['responses'][$status];
            self::assertIsArray($response);
            self::assertIsArray($response['content']);
            self::assertSame(['application/problem+json'], array_keys($response['content']));
            self::assertSame(['schema' => ['$ref' => '#/components/schemas/Problem']], $response['content']['application/problem+json']);
        }
        $ok = $operation['responses']['200'];
        self::assertIsArray($ok);
        self::assertIsArray($ok['content']);
        self::assertSame(['application/json'], array_keys($ok['content']));
        self::assertIsArray($operation['parameters']);
        self::assertEqualsCanonicalizing(['category', 'q', 'option', 'parameter', 'brand', 'priceMin', 'priceMax', 'available', 'sort', 'page', 'perPage', 'count'], array_column($operation['parameters'], 'name'));
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        foreach (['ProductPage', 'ProductListItem', 'ProductImage', 'Problem'] as $schema) {
            self::assertArrayHasKey($schema, $spec['components']['schemas']);
        }
    }

    /**
     * The response object has exactly the properties of the exported schema, and every required one is present.
     *
     * @param array<mixed> $object
     */
    private function assertKeysMatchSchema(array $object, string $schemaName): void
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        $schema = $spec['components']['schemas'][$schemaName];
        self::assertIsArray($schema);
        self::assertIsArray($schema['properties']);
        self::assertIsArray($schema['required']);

        self::assertEqualsCanonicalizing(array_keys($schema['properties']), array_keys($object), $schemaName.' keys must match the schema.');
        self::assertEqualsCanonicalizing($schema['required'], array_keys($object), $schemaName.' requires every key.');
    }

    /**
     * An error of a catalog read is never kept by a cache, and carries no cache tags.
     */
    private function assertNotStored(): void
    {
        $headers = $this->client->getResponse()->headers;
        $directives = array_map('trim', explode(',', (string) $headers->get('Cache-Control')));
        sort($directives);
        self::assertSame(['no-store', 'private'], $directives);
        self::assertFalse($headers->has('xkey'));
    }

    private function saveCategory(string $id, ?Category $parent = null, ?string $name = null, ?string $slug = null): Category
    {
        $category = CategoryFactory::createOne(['id' => $id, 'parent' => $parent, ...(null === $name ? [] : ['name' => $name]), 'slug' => $slug]);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $entityManager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        (new DoctrineCategoryRepository($entityManager, new SystemClock()))->save($category);

        return $category;
    }

    private function searchService(): SwitchableProductSearch
    {
        $service = self::getContainer()->get(SwitchableProductSearch::class);
        self::assertInstanceOf(SwitchableProductSearch::class, $service);

        return $service;
    }

    private function failingSearch(\Throwable $failure): ProductSearch
    {
        return new readonly class($failure) implements ProductSearch {
            public function __construct(private \Throwable $failure)
            {
            }

            public function search(ProductSearchCriteria $criteria): SearchResult
            {
                throw $this->failure;
            }

            public function facets(ProductSearchCriteria $criteria): SearchFacets
            {
                throw $this->failure;
            }

            public function suggest(string $phrase, int $limit): array
            {
                throw $this->failure;
            }

            public function similar(string $productId, int $limit): array
            {
                throw $this->failure;
            }
        };
    }

    /**
     * @param array<string, string> $parameters
     */
    private function tagged(string $name, string $brand, array $parameters): ProductDocument
    {
        return ProductDocumentFactory::createOne([
            'name' => $name,
            'publicId' => crc32($name),
            'brand' => $brand,
            'mainCategoryId' => self::LEAF,
            'categoryIds' => [self::LEAF],
            'categoryAncestorIds' => [self::ROOT, self::CHILD, self::LEAF],
            'filterableParameters' => array_map(
                static fn (string $parameter, string $value): array => ['name' => $parameter, 'value' => $value],
                array_keys($parameters),
                array_values($parameters),
            ),
        ]);
    }

    private function priced(string $name, string $main, int $gross, string $id): ProductDocument
    {
        return ProductDocumentFactory::createOne([
            'id' => $id,
            'name' => $name,
            'publicId' => crc32($name),
            'mainCategoryId' => $main,
            'categoryIds' => [$main],
            'categoryAncestorIds' => [$main],
            'variants' => [new VariantDocument($gross, true, [])],
            'fromGross' => $gross,
        ]);
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<string>
     */
    private function sortedNames(array $body): array
    {
        $names = array_map(static fn (mixed $name): string => \is_string($name) ? $name : throw new \LogicException('A name is a text.'), array_column($this->items($body), 'name'));
        sort($names);

        return $names;
    }

    /**
     * @param array<string, scalar|list<string>> $parameters
     */
    private function facetsUrl(array $parameters): string
    {
        return str_replace('/api/v1/products?', '/api/v1/product-facets?', $this->url($parameters));
    }

    /**
     * @param list<string>                         $ancestors
     * @param array{key: string, alt: string}|null $image
     */
    private function document(string $name, string $main, array $ancestors, ?array $image = null): ProductDocument
    {
        return ProductDocumentFactory::createOne([
            'name' => $name,
            'publicId' => crc32($name),
            'mainCategoryId' => $main,
            'categoryIds' => [$main],
            'categoryAncestorIds' => $ancestors,
            'mainImage' => $image,
        ]);
    }

    private function index(ProductDocument ...$documents): void
    {
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(2.0), $this->alias());
        foreach ($documents as $document) {
            $indexer->index($document);
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    /**
     * @return array<mixed>
     */
    private function get(string $uri): array
    {
        $this->client->request('GET', $uri);
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $body): array
    {
        self::assertIsArray($body['items']);
        /** @var list<array<string, mixed>> $items */
        $items = $body['items'];

        return $items;
    }
}
