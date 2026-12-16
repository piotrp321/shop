<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Application\Port\ProductSearch;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchFacets;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchResult;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Tests\Functional\Shared\Sentry\SentryEnvironment;
use App\Tests\Support\SwitchableProductSearch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The product list of the store when the search cannot answer (docs/features/overload-protection/spec.md, R1, R2): no free
 * search place of the pod or a transient failure of the index is a 503 at once, with `Retry-After` and a `detail` for the
 * client, never stored by a cache, and not a Sentry event (the cause is the event `search_unavailable` of the log).
 * A permanent failure of the index stays a 500 and an event.
 */
final class ProductListOverloadTest extends WebTestCase
{
    use SentryEnvironment;

    private KernelBrowser $client;
    private int $searches = 0;
    private ?\Throwable $failure = null;

    protected function setUp(): void
    {
        $this->enableSentry();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $switchable = self::getContainer()->get(SwitchableProductSearch::class);
        \assert($switchable instanceof SwitchableProductSearch);
        $switchable->use(new class($this) implements ProductSearch {
            public function __construct(private readonly ProductListOverloadTest $test)
            {
            }

            public function search(ProductSearchCriteria $criteria): SearchResult
            {
                return $this->test->searched();
            }

            public function facets(ProductSearchCriteria $criteria): SearchFacets
            {
                throw new \LogicException('Not used.');
            }

            public function suggest(string $phrase, int $limit): array
            {
                throw new \LogicException('Not used.');
            }

            public function similar(string $productId, int $limit): array
            {
                throw new \LogicException('Not used.');
            }
        });
    }

    public function testWithoutAFreeSearchPlaceTheListIsRefusedAtOnceWithRetryAfterAndNoEvent(): void
    {
        $slots = self::getContainer()->get('app.search.execution_slots');
        \assert($slots instanceof ExecutionSlots);
        $count = self::getContainer()->getParameter('app.search.slots');
        \assert(\is_int($count));

        $this->holding($slots, $count, fn () => $this->client->request('GET', '/api/v1/products?q=buty'));

        $this->assertRetryLater();
        self::assertSame(0, $this->searches, 'the index is not asked');
        self::assertSame([], self::sentry($this->client->getContainer())->envelopes());
    }

    public function testATransientFailureOfTheSearchIsA503WithRetryAfterAndNoEvent(): void
    {
        $this->failure = new SearchUnavailable('Elasticsearch is unreachable (search): Connection refused');

        $this->client->request('GET', '/api/v1/products');

        $this->assertRetryLater();
        self::assertStringNotContainsString('Elasticsearch', (string) $this->client->getResponse()->getContent());
        self::assertSame([], self::sentry($this->client->getContainer())->envelopes());
    }

    public function testAPermanentFailureOfTheSearchIsStillA500AndAnEvent(): void
    {
        $this->failure = new SearchIndexError('mapping broken');

        $this->client->request('GET', '/api/v1/products');

        self::assertResponseStatusCodeSame(500);
        self::assertCount(1, self::sentry($this->client->getContainer())->items('event'));
    }

    /**
     * @internal the search behind the places
     */
    public function searched(): never
    {
        ++$this->searches;

        throw $this->failure ?? new \LogicException('Only failures are searched in this test.');
    }

    private function holding(ExecutionSlots $slots, int $places, \Closure $work): void
    {
        if (0 === $places) {
            $work();

            return;
        }
        $slots->run(function () use ($slots, $places, $work): void {
            $this->holding($slots, $places - 1, $work);
        });
    }

    private function assertRetryLater(): void
    {
        self::assertResponseStatusCodeSame(503);
        $response = $this->client->getResponse();
        self::assertSame('5', $response->headers->get('Retry-After'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $problem = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame('Lista produktów jest chwilowo niedostępna. Spróbuj ponownie za chwilę.', $problem['detail'] ?? null);
    }
}
