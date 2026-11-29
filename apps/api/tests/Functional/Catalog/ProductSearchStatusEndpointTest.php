<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Application\Port\ProductIndexStatus;
use App\Catalog\Application\Search\ProductIndexing;
use App\Catalog\Application\Search\ReindexOutcome;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/products/{id}/search-status?version=N (docs/features/admin-queries/spec.md, D12): whether the index
 * the list of the panel reads holds the product at the version N or a later one, so the panel can refresh its list once
 * its own write is visible in it. The version is the one the command of the panel answered with.
 */
final class ProductSearchStatusEndpointTest extends WebTestCase
{
    use Factories;
    use ProductAdminEndpointTestTrait;

    private const string UNKNOWN_ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    public function testTheVersionOfEveryWriteOfTheProductIsInTheAnswerOfTheCommandAndRisesWithEachOne(): void
    {
        $created = $this->createProduct();
        $edited = $this->api('PUT', '/api/v1/admin/products/'.self::string($created['id']), $this->editBody($created, ['name' => 'Buty trailowe']));
        self::assertResponseStatusCodeSame(200);
        $published = $this->publish($edited);
        $withdrawn = $this->api('POST', '/api/v1/admin/products/'.self::string($created['id']).'/unpublish', ['version' => $published['version']]);
        self::assertResponseStatusCodeSame(200);

        $versions = array_map(self::int(...), [$created['version'], $edited['version'], $published['version'], $withdrawn['version']]);

        self::assertSame($versions, array_values(array_unique($versions)));
        $sorted = $versions;
        sort($sorted);
        self::assertSame($sorted, $versions, 'every write answers with a higher version than the one before');
        self::assertSame($withdrawn['version'], $this->connection->fetchOne('SELECT version FROM catalog_product WHERE id = ?', [$created['id']]));
    }

    public function testAProductThatTheIndexDoesNotHoldYetIsNotIndexed(): void
    {
        $product = $this->createProduct();

        $body = $this->searchStatus(self::string($product['id']), self::int($product['version']));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertSame(['indexed' => false], $body);
        $this->assertKeysMatchSchema($body, 'ProductSearchStatusResponse');
    }

    public function testASeriesOfWritesIsIndexedWhenTheIndexHoldsTheNewestOfThemAndItIsNotBefore(): void
    {
        $created = $this->createProduct();
        $id = self::string($created['id']);
        $edited = $this->api('PUT', '/api/v1/admin/products/'.$id, $this->editBody($created, ['name' => 'Buty trailowe']));
        $latest = $this->publish($edited);
        $version = self::int($latest['version']);

        self::assertSame(['indexed' => false], $this->searchStatus($id, $version), 'nothing written to the index yet');

        $this->index($id);
        self::assertSame(['indexed' => true], $this->searchStatus($id, $version), 'the document of the newest write');
        self::assertSame(['indexed' => true], $this->searchStatus($id, $version - 1), 'a version older than the one of the document');
        self::assertSame(['indexed' => true], $this->searchStatus($id, 1));
        self::assertSame(['indexed' => false], $this->searchStatus($id, $version + 1), 'a write the index has not seen');
    }

    public function testADocumentThatIsWrittenButNotYetRefreshedIsNotIndexed(): void
    {
        $created = $this->createProduct();
        $id = self::string($created['id']);
        $this->index($id);
        $edited = $this->api('PUT', '/api/v1/admin/products/'.$id, $this->editBody($created, ['name' => 'Buty trailowe']));
        $this->writeWithoutRefresh($id);

        // The index holds the newer document (a read by id would show it), but the search, and so the list, does not see it yet.
        self::assertSame(['indexed' => false], $this->searchStatus($id, self::int($edited['version'])));
    }

    public function testAnIdInUpperCaseIsTheSameProduct(): void
    {
        $created = $this->createProduct();
        $id = self::string($created['id']);
        $this->index($id);

        foreach (InputValues::equivalentUuidForms($id) as [$upper]) {
            self::assertSame(['indexed' => true], $this->searchStatus($upper, self::int($created['version'])));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownProducts(): iterable
    {
        yield 'a product that does not exist' => [self::UNKNOWN_ID];
        yield from InputValues::uuidsOutsideTheVersions();
        yield 'not an id' => ['not-an-id'];
    }

    #[DataProvider('unknownProducts')]
    public function testAnUnknownProductIsNotFound(string $id): void
    {
        $this->searchStatus($id, 1);

        $this->assertProblem(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedQueries(): iterable
    {
        yield 'no version' => [''];
        yield 'empty version' => ['version='];
        yield 'not a number' => ['version=abc'];
        yield 'a fraction' => ['version=1.5'];
        yield 'with an exponent' => ['version=1e3'];
        yield 'with a sign' => ['version=%2B2'];
        yield 'zero' => ['version=0'];
        yield 'negative' => ['version=-3'];
        yield 'beyond the integers' => ['version=99999999999999999999'];
        yield 'a list' => ['version[]=1'];
        yield 'digits with a space' => ['version=1%202'];
    }

    #[DataProvider('rejectedQueries')]
    public function testABadVersionIsRejectedWithAViolationOfIt(string $query): void
    {
        $product = $this->createProduct();

        $this->api('GET', '/api/v1/admin/products/'.self::string($product['id']).'/search-status'.('' === $query ? '' : '?'.$query));

        $problem = $this->assertProblem(400);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame('version', self::list($problem['violations'])[0]['propertyPath'] ?? null);
        self::assertNotSame('', self::list($problem['violations'])[0]['title'] ?? '');
    }

    public function testAnUnavailableIndexIs503WithRetryAfter(): void
    {
        $product = $this->createProduct();
        self::getContainer()->set(ProductIndexStatus::class, new class implements ProductIndexStatus {
            public function indexedVersion(string $productId): ?int
            {
                throw new SearchUnavailable('Elasticsearch is unreachable (search): Connection refused');
            }
        });

        $this->searchStatus(self::string($product['id']), 1);

        self::assertResponseStatusCodeSame(503);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertStringNotContainsString('refused', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{list<string>|null, int}>
     */
    public static function readers(): iterable
    {
        yield 'without a token' => [null, 401];
        yield 'a member without a staff role' => [[], 403];
        yield 'support' => [['support'], 200];
        yield 'warehouse' => [['warehouse'], 200];
        yield 'marketing' => [['marketing'], 200];
        yield 'admin' => [['admin'], 200];
    }

    /**
     * @param list<string>|null $roles
     */
    #[DataProvider('readers')]
    public function testOnlyStaffReadsTheStatus(?array $roles, int $expected): void
    {
        $product = $this->createProduct();

        $this->api('GET', '/api/v1/admin/products/'.self::string($product['id']).'/search-status?version=1', token: null === $roles ? null : TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame($expected);
    }

    public function testATokenOfTheShopRealmIsUnauthorized(): void
    {
        $this->api('GET', '/api/v1/admin/products/'.self::UNKNOWN_ID.'/search-status?version=1', token: TestTokenFactory::customer());

        $this->assertUnauthorized();
    }

    /**
     * @return array<mixed>
     */
    private function searchStatus(string $id, int $version): array
    {
        return $this->api('GET', '/api/v1/admin/products/'.$id.'/search-status?version='.$version);
    }

    /**
     * Writes the product to the index of the tests the way the application does and makes the search see it.
     */
    private function index(string $id): void
    {
        $this->writeWithoutRefresh($id);
        $this->clients()->create(5.0)->indices()->refresh(['index' => $this->alias()]);
    }

    private function writeWithoutRefresh(string $id): void
    {
        $indexing = self::getContainer()->get(ProductIndexing::class);
        \assert($indexing instanceof ProductIndexing);
        self::assertSame(ReindexOutcome::Indexed, $indexing->reindex($id));
    }

    private function clients(): ElasticsearchClientFactory
    {
        $clients = self::getContainer()->get('test.'.ElasticsearchClientFactory::class);
        \assert($clients instanceof ElasticsearchClientFactory);

        return $clients;
    }

    private function alias(): string
    {
        $alias = self::getContainer()->getParameter('app.search.alias');
        \assert(\is_string($alias));

        return $alias;
    }

    private static function int(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }
}
