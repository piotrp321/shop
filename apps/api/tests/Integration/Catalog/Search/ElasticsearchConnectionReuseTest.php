<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Infrastructure\Search\ElasticsearchClientFactory;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;

/**
 * Every HTTP request of the API builds new clients. In the web mode they reuse the persistent connection of the PHP
 * thread instead of opening one per request, whose TIME_WAIT sockets exhaust the ephemeral ports towards
 * Elasticsearch; a command or a worker keeps its clients and gets no persistent connection.
 */
final class ElasticsearchConnectionReuseTest extends TestCase
{
    private const int CLIENTS = 20;

    public function testClientsBuiltForSeparateRequestsReuseThePersistentConnection(): void
    {
        $factory = new ElasticsearchClientFactory(self::url(), 1.0, persistentConnections: true);
        $before = self::openedHttpConnections($factory->create(5.0));

        for ($i = 0; $i < self::CLIENTS; ++$i) {
            $factory->create(5.0)->info();
        }

        // Other clients of the node (its own healthcheck every 10 s) may open a connection in the meantime; one
        // connection per client would open CLIENTS of them.
        self::assertLessThanOrEqual(2, self::openedHttpConnections($factory->create(5.0)) - $before);
    }

    public function testWithoutPersistentConnectionsEveryClientOpensItsOwn(): void
    {
        $factory = new ElasticsearchClientFactory(self::url(), 1.0);
        $before = self::openedHttpConnections($factory->create(5.0));

        for ($i = 0; $i < self::CLIENTS; ++$i) {
            $factory->create(5.0)->info();
        }

        self::assertGreaterThanOrEqual(self::CLIENTS, self::openedHttpConnections($factory->create(5.0)) - $before);
    }

    private static function openedHttpConnections(Client $client): int
    {
        $response = $client->nodes()->stats(['metric' => 'http']);
        self::assertInstanceOf(Elasticsearch::class, $response);
        /** @var array{nodes: array<string, array{http: array{total_opened: int}}>} $stats */
        $stats = $response->asArray();

        return array_sum(array_map(static fn (array $node): int => $node['http']['total_opened'], $stats['nodes']));
    }

    private static function url(): string
    {
        $url = $_SERVER['ELASTICSEARCH_URL'] ?? getenv('ELASTICSEARCH_URL');
        self::assertIsString($url, 'ELASTICSEARCH_URL is not set.');

        return $url;
    }
}
