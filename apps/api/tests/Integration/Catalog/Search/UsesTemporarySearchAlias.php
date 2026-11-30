<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use App\Catalog\Infrastructure\Search\ElasticsearchErrorClassifier;
use App\Catalog\Infrastructure\Search\ElasticsearchSearchIndexMaintenance;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\Attributes\After;
use Psr\Http\Client\ClientInterface;

/**
 * Each test gets its own alias (test_<random>, never matching test_products_*) on the real Elasticsearch;
 * every index of the alias is deleted after the test.
 */
trait UsesTemporarySearchAlias
{
    private ?string $temporaryAlias = null;

    protected function alias(): string
    {
        return $this->temporaryAlias ??= 'test_'.bin2hex(random_bytes(6));
    }

    protected static function clientFactory(): ElasticsearchClientFactory
    {
        $url = $_SERVER['ELASTICSEARCH_URL'] ?? getenv('ELASTICSEARCH_URL');
        self::assertIsString($url, 'ELASTICSEARCH_URL is not set.');

        return new ElasticsearchClientFactory($url, 1.0);
    }

    protected static function esClient(): Client
    {
        return self::clientFactory()->create(30.0);
    }

    /**
     * @param ClientInterface|null       $longHttpClient the transport of the bulk writes, index creation and refresh
     * @param (\Closure(int): void)|null $sleeper        replaces the wait between the attempts of a bulk write
     */
    protected function maintenance(?ClientInterface $httpClient = null, ?ProductIndexDefinition $definition = null, ?ClientInterface $longHttpClient = null, ?\Closure $sleeper = null): ElasticsearchSearchIndexMaintenance
    {
        $factory = self::clientFactory();

        return new ElasticsearchSearchIndexMaintenance(
            null === $httpClient ? $factory->create(2.0) : $factory->createWith($httpClient),
            null === $longHttpClient ? $factory->create(30.0) : $factory->createWith($longHttpClient),
            $definition ?? new ProductIndexDefinition(0),
            $this->alias(),
            $sleeper,
        );
    }

    /**
     * @return list<string> the indexes the alias points to, sorted
     */
    protected function aliasTargets(): array
    {
        return $this->targetsOf($this->alias());
    }

    /**
     * @return list<string> the indexes the rebuild alias (<alias>-rebuild) points to, sorted
     */
    protected function rebuildAliasTargets(): array
    {
        return $this->targetsOf($this->alias().'-rebuild');
    }

    /**
     * @return list<string> the indexes the published alias (<alias>-published) points to, sorted
     */
    protected function publishedAliasTargets(): array
    {
        return $this->targetsOf($this->alias().'-published');
    }

    /**
     * The filter of the published alias on the given index, null when the alias has none or is not on the index.
     *
     * @return array<mixed>|null
     */
    protected function publishedAliasFilter(string $index): ?array
    {
        $response = self::esClient()->indices()->getAlias(['index' => $index, 'name' => $this->alias().'-published']);
        \assert($response instanceof Elasticsearch);
        $filter = self::esValue($response->asArray(), $index, 'aliases', $this->alias().'-published', 'filter');

        return \is_array($filter) ? $filter : null;
    }

    /**
     * The value at the nested keys of a decoded response, null when any level is missing.
     */
    protected static function esValue(mixed $data, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function targetsOf(string $alias): array
    {
        $client = self::esClient();
        $response = ElasticsearchErrorClassifier::request('read alias', static fn () => $client->indices()->getAlias(['name' => $alias]), [404]);
        if (404 === $response->getStatusCode()) {
            return [];
        }
        $targets = array_map('strval', array_keys($response->asArray()));
        sort($targets);

        return $targets;
    }

    /**
     * @return list<string> every index named <alias>_*, sorted
     */
    protected function aliasIndexes(): array
    {
        $response = self::esClient()->cat()->indices(['index' => $this->alias().'_*', 'h' => 'index', 'format' => 'json', 'expand_wildcards' => 'all']);
        \assert($response instanceof Elasticsearch);
        $names = [];
        foreach ($response->asArray() as $row) {
            \assert(\is_array($row) && \is_string($row['index']));
            $names[] = $row['index'];
        }
        sort($names);

        return $names;
    }

    protected function indexExists(string $index): bool
    {
        $response = self::esClient()->indices()->exists(['index' => $index]);
        \assert($response instanceof Elasticsearch);

        return $response->asBool();
    }

    #[After]
    protected function deleteTemporaryIndexes(): void
    {
        if (null === $this->temporaryAlias) {
            return;
        }
        $names = $this->aliasIndexes();
        // A plain index named like the alias (not the alias itself).
        if ([] === $this->aliasTargets() && $this->indexExists($this->temporaryAlias)) {
            $names[] = $this->temporaryAlias;
        }
        if ([] !== $names) {
            self::esClient()->indices()->delete(['index' => implode(',', $names)]);
        }
    }
}
