<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\ProductIndexStatus;
use App\Catalog\Application\Search\SearchIndexError;
use Elastic\Elasticsearch\Client;

/**
 * The `product_version` of the document of a product as a search of the alias `products` sees it (docs/features/
 * admin-queries/spec.md, D12): a search by `ids` that returns the doc values of the field, and nothing else. Never a read
 * by id (GET, mget): it sees a document as soon as it is written, before the refresh of the index that makes it visible to
 * a search, so it would confirm a change that the list of the panel does not show yet.
 */
final readonly class ElasticsearchProductIndexStatus implements ProductIndexStatus
{
    public function __construct(private Client $client, private string $alias)
    {
    }

    public function indexedVersion(string $productId): ?int
    {
        $response = ElasticsearchErrorClassifier::request('read the version of a product in the index', fn () => $this->client->search(['index' => $this->alias, 'allow_partial_search_results' => false, 'body' => SearchStatsGroup::IndexStatus->on([
            'size' => 1,
            'track_total_hits' => false,
            '_source' => false,
            'docvalue_fields' => ['product_version'],
            'query' => ['ids' => ['values' => [$productId]]],
        ])]))->asArray();
        $response = ElasticsearchErrorClassifier::whole('read the version of a product in the index', $response);
        $hits = \is_array($response['hits'] ?? null) ? ($response['hits']['hits'] ?? null) : null;
        if (!\is_array($hits)) {
            throw new SearchIndexError('Elasticsearch returned a search response without hits.');
        }
        $hit = $hits[0] ?? null;
        $versions = \is_array($hit) && \is_array($hit['fields'] ?? null) ? ($hit['fields']['product_version'] ?? null) : null;
        $version = \is_array($versions) ? ($versions[0] ?? null) : null;

        return \is_int($version) ? $version : null;
    }
}
