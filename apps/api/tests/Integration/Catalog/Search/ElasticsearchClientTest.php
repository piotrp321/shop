<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Catalog\Infrastructure\Search\ElasticsearchErrorClassifier;
use App\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Tests\Support\Monotonic;
use Elastic\Elasticsearch\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The client stack (Psr18Client, elastic/transport, the error classifier) without a running Elasticsearch:
 * an unreachable host and canned responses.
 */
final class ElasticsearchClientTest extends TestCase
{
    public function testUnreachableHostGivesSearchUnavailableWithinTwoSeconds(): void
    {
        // TEST-NET-1 (RFC 5737): never routed, so the connection attempt hangs until the connect timeout.
        $client = new ElasticsearchClientFactory('http://192.0.2.1:9200', 1.0)->create(2.0);

        $start = Monotonic::seconds();
        try {
            ElasticsearchErrorClassifier::request('ping', static fn () => $client->info());
            self::fail('No exception for an unreachable host.');
        } catch (SearchUnavailable) {
        }

        self::assertLessThan(2.0, Monotonic::seconds() - $start);
    }

    public function testUnreachableHostMessageNamesTheNetworkCause(): void
    {
        // The transport wraps the network error in "Exceeded maximum number of retries (0)", which says nothing.
        $client = new ElasticsearchClientFactory('http://elasticsearch:9200', 1.0)->createWith(new Psr18Client(new MockHttpClient(
            new MockResponse('', ['error' => 'Could not resolve host: elasticsearch']),
        )));

        try {
            ElasticsearchErrorClassifier::request('ping', static fn () => $client->info());
            self::fail('No exception for an unreachable host.');
        } catch (SearchUnavailable $e) {
            self::assertStringContainsString('Could not resolve host: elasticsearch', $e->getMessage());
            self::assertStringNotContainsString('Exceeded maximum number of retries', $e->getMessage());
        }
    }

    public function testCredentialsGoInTheAuthorizationHeaderNeverInTheUrl(): void
    {
        $seen = ['url' => '', 'headers' => []];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $normalized = $options['normalized_headers'] ?? [];
            $seen = ['url' => $url, 'headers' => \is_array($normalized) ? ($normalized['authorization'] ?? []) : []];

            return new MockResponse('{}', ['response_headers' => ['content-type: application/json', 'x-elastic-product: Elasticsearch']]);
        });

        new ElasticsearchClientFactory('http://elasticsearch:9200', 1.0, false, 'shop', 'pa55')->createWith(new Psr18Client($http))->info();

        self::assertSame(['Authorization: Basic '.base64_encode('shop:pa55')], $seen['headers']);
        self::assertStringNotContainsString('pa55', $seen['url']);
    }

    /**
     * @return iterable<string, array{int, string, class-string<\Throwable>}>
     */
    public static function errorResponses(): iterable
    {
        yield '429 too many requests' => [429, 'es_rejected_execution_exception', SearchUnavailable::class];
        yield '503 unavailable' => [503, 'no_shard_available_action_exception', SearchUnavailable::class];
        yield '502 bad gateway' => [502, 'bad_gateway', SearchUnavailable::class];
        yield '504 gateway timeout' => [504, 'gateway_timeout', SearchUnavailable::class];
        yield 'rejected execution with another status' => [500, 'es_rejected_execution_exception', SearchUnavailable::class];
        yield '400 bad request' => [400, 'illegal_argument_exception', SearchIndexError::class];
        yield '404 not found' => [404, 'index_not_found_exception', SearchIndexError::class];
        yield '500 internal error' => [500, 'null_pointer_exception', SearchIndexError::class];
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('errorResponses')]
    public function testClassifiesErrorResponses(int $status, string $errorType, string $expected): void
    {
        $client = $this->clientAnswering(self::errorResponse($status, $errorType));

        $this->expectException($expected);

        ElasticsearchErrorClassifier::request('search', static fn () => $client->search(['index' => 'test_products']));
    }

    public function testAcceptedErrorStatusIsReturnedAsAResponse(): void
    {
        $client = $this->clientAnswering(self::errorResponse(404, 'aliases_not_found_exception'));

        $response = ElasticsearchErrorClassifier::request('read alias', static fn () => $client->indices()->getAlias(['name' => 'test_products']), [404]);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testNetworkErrorIsNotRetriedAndDoesNotMarkTheOnlyNodeDead(): void
    {
        $http = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection reset by peer']),
            self::okResponse(['cluster_name' => 'test']),
        ]);
        $client = new ElasticsearchClientFactory('http://elasticsearch:9200', 1.0)->createWith(new Psr18Client($http));

        try {
            ElasticsearchErrorClassifier::request('ping', static fn () => $client->info());
            self::fail('No exception for a network error.');
        } catch (SearchUnavailable) {
        }
        self::assertSame(1, $http->getRequestsCount(), 'The client retried the request.');

        $response = ElasticsearchErrorClassifier::request('ping', static fn () => $client->info());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->getRequestsCount());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function partialAnswers(): iterable
    {
        yield 'a failed shard' => [['timed_out' => false, '_shards' => ['total' => 1, 'successful' => 0, 'skipped' => 0, 'failed' => 1]], '1 failed shards'];
        yield 'a timed out search' => [['timed_out' => true, '_shards' => ['total' => 1, 'successful' => 1, 'skipped' => 0, 'failed' => 0]], 'timed out'];
    }

    /**
     * A partial answer of Elasticsearch (200 with a failed shard or timed out) is a transient failure, never a listing
     * with some products or facets missing; the searches ask Elasticsearch for no partial results in the first place.
     *
     * @param array<string, mixed> $partial
     */
    #[DataProvider('partialAnswers')]
    public function testAPartialAnswerOfAListingIsUnavailableAndNotAResult(array $partial, string $cause): void
    {
        $bodies = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies, $partial): MockResponse {
            $body = \is_string($options['body'] ?? null) ? $options['body'] : '';
            $bodies[] = $body;
            $searches = intdiv(\count(array_filter(explode("\n", $body), static fn (string $line): bool => '' !== $line)), 2);
            $part = $partial + ['took' => 1, 'hits' => ['total' => ['value' => 0, 'relation' => 'eq'], 'hits' => []], 'status' => 200];

            return self::okResponse(['took' => 1, 'responses' => array_fill(0, $searches, $part)]);
        });
        $search = new ElasticsearchProductSearch(new ElasticsearchClientFactory('http://elasticsearch:9200', 1.0)->createWith(new Psr18Client($http)), 'test_products');

        try {
            $search->search(new ProductSearchCriteria(1, 24));
            self::fail('A partial answer passed for a listing.');
        } catch (SearchUnavailable $e) {
            self::assertStringContainsString($cause, $e->getMessage());
        }
        self::assertStringContainsString('"allow_partial_search_results":false', $bodies[0]);
    }

    private function clientAnswering(MockResponse $response): Client
    {
        return new ElasticsearchClientFactory('http://elasticsearch:9200', 1.0)->createWith(new Psr18Client(new MockHttpClient($response)));
    }

    private static function errorResponse(int $status, string $type): MockResponse
    {
        return new MockResponse(
            json_encode(['error' => ['type' => $type, 'reason' => 'canned'], 'status' => $status], \JSON_THROW_ON_ERROR),
            ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json', 'x-elastic-product' => 'Elasticsearch']],
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function okResponse(array $body): MockResponse
    {
        return new MockResponse(
            json_encode($body, \JSON_THROW_ON_ERROR),
            ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json', 'x-elastic-product' => 'Elasticsearch']],
        );
    }
}
