<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\BackofficeProductSource;
use App\Catalog\Application\Port\ProductSearchSource;
use App\Catalog\Application\Query\BackofficeProduct;
use App\Catalog\Application\Query\FallbackUsed;
use App\Catalog\Application\Query\ProductListBusy;
use App\Catalog\Application\Query\ProductSort;
use App\Catalog\Application\Search\ProductDocumentBuilder;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalBackofficeProductSource;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use App\Catalog\Infrastructure\Search\ElasticsearchBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ElasticsearchProductIndexer;
use App\Catalog\Infrastructure\Search\IndexFirstBackofficeProductSource;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Shared\Domain\BoundedCount;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Support\Search\FaultingHttpClient;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which source answers the product list of the panel (docs/features/admin-queries/spec.md, D14): the index while it can,
 * and when it cannot (it does not answer, answers too slowly, refuses, or the alias points to an index of an older
 * definition, which would answer with silently wrong results) the database, through at most two places at once for the
 * whole API, with the use marked for the response (`degraded`) and the event `search_unavailable` with its cause in the
 * log. A failure of the database itself (a statement cancelled by its time limit) is not hidden.
 */
final class IndexFirstBackofficeProductSourceTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    private Connection $connection;
    private FaultingHttpClient $http;
    private DbalBackofficeProductSource $database;
    private FallbackUsed $used;
    private TestHandler $log;
    private IndexFirstBackofficeProductSource $source;
    private ExecutionSlots $searchSlots;
    private ?string $slotsDirectory = null;
    /** @var list<Connection> */
    private array $others = [];

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $this->database = new DbalBackofficeProductSource($connection, new BoundedCounter($connection));
        $this->maintenance()->setup();
        $this->seed();
        $this->http = new FaultingHttpClient(self::clientFactory()->httpClient(2.0));
        $this->source = $this->sourceOver($this->database);
    }

    protected function tearDown(): void
    {
        foreach ($this->others as $other) {
            $other->close();
        }
        if (null !== $this->slotsDirectory) {
            self::removeSlots($this->slotsDirectory);
        }
        parent::tearDown();
    }

    public function testWhileTheIndexAnswersTheListComesFromItAndTheDatabaseIsNotAsked(): void
    {
        $database = new CountingBackofficeProductSource($this->database);
        $source = $this->sourceOver($database);

        $page = $source->page('termos', null, null, null, ProductSort::Name, 10);
        $count = $source->count('termos', null, null);

        self::assertSame(['Termos stalowy', 'TERMOS stalowy'], array_map(static fn (BackofficeProduct $p): string => $p->name, $page));
        self::assertEquals(new BoundedCount(2, false), $count);
        self::assertSame(['page' => 0, 'count' => 0], $database->calls);
        self::assertFalse($this->used->isMarked());
        self::assertSame([], $this->log->getRecords());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function causes(): iterable
    {
        yield 'the connection is refused' => [FaultingHttpClient::REFUSED, 'connection'];
        yield 'the answer takes too long' => [FaultingHttpClient::TIMEOUT, 'timeout'];
        yield 'the cluster is unavailable (503)' => [FaultingHttpClient::UNAVAILABLE, 'unavailable'];
        yield 'the cluster rejects the request (429)' => [FaultingHttpClient::REJECTED, 'rejected'];
        yield 'the cluster refuses the query for good (400)' => [FaultingHttpClient::BAD_REQUEST, 'error'];
    }

    #[DataProvider('causes')]
    public function testWhenTheIndexFailsTheListComesFromTheDatabaseAndTheUseIsMarkedAndLogged(string $fault, string $cause): void
    {
        $this->http->fault = $fault;

        $page = $this->source->page('termos', null, null, null, ProductSort::Name, 10);

        self::assertSame($this->names($this->database->page('termos', null, null, null, ProductSort::Name, 10)), $this->names($page));
        self::assertNotSame([], $page);
        self::assertTrue($this->used->isMarked());
        $this->assertLogged($cause);
    }

    public function testWhenTheAliasPointsToAnIndexOfAnOlderDefinitionTheListComesFromTheDatabase(): void
    {
        // The index of a definition that did not have the fields of the list: asked for them it would answer, silently, with nothing.
        $this->indexEverything();
        self::esClient()->indices()->putMapping(['index' => $this->alias(), 'body' => ['_meta' => ['definition_hash' => 'of-an-older-definition']]]);

        $page = $this->source->page('termos', null, null, null, ProductSort::Name, 10);

        self::assertSame($this->names($this->database->page('termos', null, null, null, ProductSort::Name, 10)), $this->names($page));
        self::assertTrue($this->used->isMarked());
        $this->assertLogged('outdated_index');
    }

    public function testAnIndexOfTheCurrentDefinitionIsUsed(): void
    {
        $this->indexEverything();
        $database = new CountingBackofficeProductSource($this->database);

        $this->sourceOver($database)->page('termos', null, null, null, ProductSort::Name, 10);

        self::assertSame(0, $database->calls['page']);
        self::assertFalse($this->used->isMarked());
    }

    public function testTheCountFollowsThePageToTheDatabaseWithoutAskingTheIndexAgain(): void
    {
        $this->http->fault = FaultingHttpClient::TIMEOUT;
        $this->source->page(null, null, null, null, ProductSort::Name, 10);
        $asked = $this->http->requests;

        $count = $this->source->count(null, null, null, false, 5);

        self::assertSame($asked, $this->http->requests, 'the index that just failed is not asked again in the same request');
        self::assertEquals($this->database->count(null, null, null, false, 5), $count);
        self::assertTrue($this->used->isMarked());
    }

    public function testASecondRequestAsksTheIndexAgain(): void
    {
        $this->indexEverything();
        $this->http->fault = FaultingHttpClient::REFUSED;
        $this->source->page(null, null, null, null, ProductSort::Name, 10);
        self::assertTrue($this->used->isMarked());

        // A new request: the handler clears the mark, the cluster is back.
        $this->used->clear();
        $this->http->fault = null;
        $database = new CountingBackofficeProductSource($this->database);
        $source = $this->sourceOver($database);
        $source->page(null, null, null, null, ProductSort::Name, 10);

        self::assertSame(0, $database->calls['page']);
        self::assertFalse($this->used->isMarked());
    }

    public function testTheSummariesAlwaysComeFromTheDatabase(): void
    {
        $ids = array_map(static fn (BackofficeProduct $p): string => $p->id, $this->database->page('termos', null, null, null, ProductSort::Name, 10));

        self::assertEquals($this->database->summaries($ids), $this->source->summaries($ids));
        self::assertFalse($this->used->isMarked());
    }

    public function testWhileTwoFallbackQueriesRunTheThirdIsRefusedAndNothingIsRead(): void
    {
        $this->http->fault = FaultingHttpClient::REFUSED;
        $database = new CountingBackofficeProductSource($this->database);
        $source = $this->sourceOver($database);

        $refused = false;
        new PostgresFallbackSlots($this->other())->run(function () use ($source, &$refused): mixed {
            return new PostgresFallbackSlots($this->other())->run(static function () use ($source, &$refused): null {
                try {
                    $source->page(null, null, null, null, ProductSort::Name, 10);
                } catch (ProductListBusy) {
                    $refused = true;
                }

                return null;
            });
        });

        self::assertTrue($refused);
        self::assertSame(0, $database->calls['page'], 'a refused fallback never reaches the database');
    }

    public function testTheIndexThatAnswersIsNotHeldUpByBusyFallbackPlaces(): void
    {
        $result = null;
        new PostgresFallbackSlots($this->other())->run(function () use (&$result): mixed {
            return new PostgresFallbackSlots($this->other())->run(function () use (&$result): null {
                $result = $this->source->count('termos', null, null);

                return null;
            });
        });

        self::assertEquals(new BoundedCount(2, false), $result);
    }

    public function testWithoutAFreeSearchPlaceTheListComesFromTheDatabaseWithoutAskingTheIndex(): void
    {
        $this->indexEverything();
        $requests = $this->http->requests;

        [$page, $count] = $this->searchSlots->run(fn (): array => [
            $this->source->page('termos', null, null, null, ProductSort::Name, 10),
            $this->source->count('termos', null, null),
        ]);

        self::assertSame($this->names($this->database->page('termos', null, null, null, ProductSort::Name, 10)), $this->names($page));
        self::assertEquals($this->database->count('termos', null, null), $count);
        self::assertSame($requests, $this->http->requests, 'the index is not asked without a place');
        self::assertTrue($this->used->isMarked());
        $this->assertLogged('no_slot');
    }

    public function testTheSearchPlaceIsGivenBackAfterTheIndexAnswersAndAfterItFails(): void
    {
        $this->source->page('termos', null, null, null, ProductSort::Name, 10);
        $this->http->fault = FaultingHttpClient::REFUSED;
        $this->sourceOver($this->database)->page('termos', null, null, null, ProductSort::Name, 10);

        self::assertTrue(self::runsInAFreePlace($this->searchSlots));
    }

    public function testAFallbackQueryGivesItsPlaceBackWhenItFailsAndTheFailureIsNotHidden(): void
    {
        $this->http->fault = FaultingHttpClient::REFUSED;
        $cancelled = new FailingBackofficeProductSource(self::cancelledStatement());
        $source = $this->sourceOver($cancelled);

        // More failures than places: a place that stayed taken would turn the third into a refusal.
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            try {
                $source->page(null, null, null, null, ProductSort::Name, 10);
                self::fail('The cancelled statement passes through.');
            } catch (DriverException $e) {
                self::assertSame('57014', $e->getSQLState(), 'attempt '.$attempt);
            }
        }
        self::assertCount(4, $cancelled->attempts);
    }

    public function testAFailureOfTheFallbackIsNotTakenForAFailureOfTheIndexAndCountedTwice(): void
    {
        $this->http->fault = FaultingHttpClient::REFUSED;
        $source = $this->sourceOver(new FailingBackofficeProductSource(new \RuntimeException('the database is down')));

        try {
            $source->count(null, null, null);
            self::fail('The failure of the database passes through.');
        } catch (\RuntimeException $e) {
            self::assertSame('the database is down', $e->getMessage());
        }
        self::assertCount(1, $this->log->getRecords(), 'the event is logged once, for the failure of the index');
    }

    private function sourceOver(BackofficeProductSource $database): IndexFirstBackofficeProductSource
    {
        $this->used = new FallbackUsed();
        $this->log = new TestHandler();
        $index = new ElasticsearchBackofficeProductSource(self::clientFactory()->createWith($this->http), $this->alias(), new ProductIndexDefinition(0), $this->connection);

        // One place of the search, in a directory of this test: a run of the test holds it to take it from the list.
        $this->slotsDirectory ??= sys_get_temp_dir().'/index-first-test-'.bin2hex(random_bytes(6));
        $this->searchSlots ??= new ExecutionSlots($this->slotsDirectory, 1, 'search');

        return new IndexFirstBackofficeProductSource($index, $database, new PostgresFallbackSlots($this->connection), $this->used, new Logger('test', [$this->log]), $this->searchSlots);
    }

    private function assertLogged(string $cause): void
    {
        $records = $this->log->getRecords();
        self::assertCount(1, $records, 'one event for the failure of the index');
        self::assertSame('search_unavailable', $records[0]->message);
        self::assertSame($cause, $records[0]->context['cause'] ?? null);
        self::assertSame('admin_products', $records[0]->context['surface'] ?? null);
    }

    /**
     * @param list<BackofficeProduct> $products
     *
     * @return list<string>
     */
    private function names(array $products): array
    {
        return array_map(static fn (BackofficeProduct $p): string => $p->id.'|'.$p->name, $products);
    }

    private function other(): Connection
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection->getParams();

        return $this->others[] = DriverManager::getConnection($params, new DbalConfiguration());
    }

    private static function cancelledStatement(): DriverException
    {
        $driver = new class extends \Exception implements DriverExceptionInterface {
            public function __construct()
            {
                parent::__construct('ERROR: canceling statement due to statement timeout');
            }

            public function getSQLState(): string
            {
                return '57014';
            }
        };

        return new DriverException($driver, null);
    }

    private function seed(): void
    {
        $names = ['Termos stalowy', 'TERMOS stalowy', 'Łódź kajakowa', 'Plecak zwykły', 'Namiot qx'];
        $this->connection->executeStatement("INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES ('00000000-0000-4000-8000-0000000000a1', 'Root', 'root', '/00000000-0000-4000-8000-0000000000a1/', NULL, 0, 1)");
        foreach ($names as $position => $name) {
            $this->connection->executeStatement(
                "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at)
                 VALUES (?, ?, ?, '', 'standard', '[]'::jsonb, '00000000-0000-4000-8000-0000000000a1', 1, '[]'::jsonb, ?, '2026-11-01 10:00:00+00')",
                [\sprintf('00000000-0000-4000-8000-%012d', $position + 1), 'p-'.$position, $name, ProductStatus::Published->value],
            );
        }
        $this->connection->executeStatement('ANALYZE catalog_product');
        $this->indexEverything();
    }

    private function indexEverything(): void
    {
        $source = self::getContainer()->get(ProductSearchSource::class);
        \assert($source instanceof ProductSearchSource);
        $builder = new ProductDocumentBuilder();
        $indexer = new ElasticsearchProductIndexer(self::clientFactory()->create(10.0), $this->alias());
        $version = 1_000_000;
        foreach ($source->page(null, 100) as $snapshot) {
            $indexer->index($builder->build($snapshot, null, ++$version));
        }
        self::esClient()->indices()->refresh(['index' => $this->alias()]);
    }

    private static function runsInAFreePlace(ExecutionSlots $slots): bool
    {
        $ran = false;
        $slots->run(static function () use (&$ran): void {
            $ran = true;
        });

        return $ran;
    }

    /** Removes the lock files and the directory of the search places of this test. */
    private static function removeSlots(string $directory): void
    {
        foreach (glob($directory.'/*.lock') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
