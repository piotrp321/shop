<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\SlottedProductSearch;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The search of the store listings in a search place of the pod, on the real filesystem
 * (docs/features/overload-protection/spec.md, R1, R2, R5): without a free place it is refused at once without asking the
 * index, and every transient failure is the event `search_unavailable` with its cause.
 */
final class SlottedProductSearchTest extends TestCase
{
    private string $directory;
    private ExecutionSlots $slots;
    private TestHandler $log;
    private int $calls = 0;
    private ?\Throwable $failure = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/slotted-search-test-'.bin2hex(random_bytes(6));
        $this->slots = new ExecutionSlots($this->directory, 1, 'search');
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        self::removeSlots($this->directory);
    }

    public function testASearchInAFreePlaceAnswersWithoutAnEvent(): void
    {
        $result = $this->search()->search(new ProductSearchCriteria(1, 24));

        self::assertSame(7, $result->total);
        self::assertSame(1, $this->calls);
        self::assertSame([], $this->log->getRecords());
    }

    public function testWithoutAFreePlaceTheSearchIsUnavailableAtOnceWithoutAskingTheIndex(): void
    {
        $search = $this->search();

        $failure = $this->slots->run(static function () use ($search): ?\Throwable {
            try {
                $search->search(new ProductSearchCriteria(1, 24));
            } catch (SearchUnavailable $e) {
                return $e;
            }

            return null;
        });

        self::assertInstanceOf(SearchUnavailable::class, $failure);
        self::assertSame(0, $this->calls);
        $this->assertLogged('no_slot');
    }

    public function testTheFacetsTheSuggestionsAndTheSimilarProductsNeedAPlaceToo(): void
    {
        $search = $this->search();

        $refused = $this->slots->run(static function () use ($search): int {
            $refused = 0;
            foreach ([
                static fn () => $search->facets(new ProductSearchCriteria(1, 1)),
                static fn () => $search->suggest('bu', 8),
                static fn () => $search->similar('00000000-0000-4000-8000-000000000001', 12),
            ] as $read) {
                try {
                    $read();
                } catch (SearchUnavailable) {
                    ++$refused;
                }
            }

            return $refused;
        });

        self::assertSame(3, $refused);
        self::assertSame(0, $this->calls);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failures(): iterable
    {
        yield 'timeout' => ['Elasticsearch is unreachable (search): Operation timed out after 3001 milliseconds', 'timeout'];
        yield 'connection' => ['Elasticsearch is unreachable (search): Connection refused', 'connection'];
        yield 'rejected' => ['Elasticsearch answered (search): 429 es_rejected_execution_exception: rejected execution', 'rejected'];
    }

    #[DataProvider('failures')]
    public function testATransientFailureIsLoggedWithItsCauseAndPassesThroughAndThePlaceIsGivenBack(string $message, string $cause): void
    {
        $this->failure = new SearchUnavailable($message);

        try {
            $this->search()->search(new ProductSearchCriteria(1, 24));
            self::fail('The failure passes through.');
        } catch (SearchUnavailable $e) {
            self::assertSame($this->failure, $e);
        }

        $this->assertLogged($cause);
        self::assertTrue($this->runsInAFreePlace());
    }

    public function testAPermanentFailureIsNotAnEventOfUnavailabilityAndGivesThePlaceBack(): void
    {
        $this->failure = new SearchIndexError('mapping broken');

        try {
            $this->search()->search(new ProductSearchCriteria(1, 24));
            self::fail('The failure passes through.');
        } catch (SearchIndexError) {
        }

        self::assertSame([], $this->log->getRecords());
        self::assertTrue($this->runsInAFreePlace());
    }

    private function search(): SlottedProductSearch
    {
        $inner = new class($this) implements ProductSearch {
            public function __construct(private readonly SlottedProductSearchTest $test)
            {
            }

            public function search(ProductSearchCriteria $criteria): SearchResult
            {
                return $this->test->answer();
            }

            public function facets(ProductSearchCriteria $criteria): SearchFacets
            {
                $this->test->answer();

                return SearchFacets::empty();
            }

            public function suggest(string $phrase, int $limit): array
            {
                $this->test->answer();

                return [];
            }

            public function similar(string $productId, int $limit): array
            {
                $this->test->answer();

                return [];
            }
        };

        return new SlottedProductSearch($inner, $this->slots, new Logger('test', [$this->log]));
    }

    /**
     * @internal the inner search of the test
     */
    public function answer(): SearchResult
    {
        ++$this->calls;
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return new SearchResult([], 7, 7);
    }

    private function assertLogged(string $cause): void
    {
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('search_unavailable', $records[0]->message);
        self::assertSame('listing', $records[0]->context['surface'] ?? null);
        self::assertSame($cause, $records[0]->context['cause'] ?? null);
    }

    private function runsInAFreePlace(): bool
    {
        $ran = false;
        $this->slots->run(static function () use (&$ran): void {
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
