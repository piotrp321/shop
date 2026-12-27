<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Port\SearchIndexMaintenance;
use App\Catalog\Application\Search\ActivationResult;
use App\Catalog\Application\Search\BulkResult;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Catalog\Application\Search\SetupResult;
use App\Catalog\Domain\Product\ProductStatus;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Physical indexes named <alias>_<UTC yyyymmddhhmmssmmm>_<6 hex> behind one alias.
 * $client carries the short timeout (reads, small alias corrections), $longRequestClient the long one (index creation and
 * deletion, bulk writes, refresh, the switch of the alias).
 *
 * A bulk write retries what failed transiently (items rejected with 429 or es_rejected_execution_exception, whole
 * requests answered with 429, 502, 503 or 504 or lost to a timeout) up to {@see WRITE_ATTEMPTS} times in all, waiting
 * twice as long after each failed attempt. The writes keep version_type external_gte, so repeating a document that
 * a timed-out request already indexed is harmless. An index created for a rebuild is filled with the refresh
 * disabled; {@see verify()} sets the refresh interval of the configuration. {@see setup()} sets it on the index of the alias
 * when that one has another.
 *
 * While a rebuild fills its index, that index has the rebuild alias (<alias>-rebuild), through which the single writes
 * of {@see ElasticsearchProductIndexer} reach it; at most one index has it. {@see createIndex()} takes it off every other
 * index (one left by a rebuild that crashed) before it creates the new index with it, {@see activate()} takes it off in the
 * request that switches the alias, and deleting the index removes it with the index.
 *
 * The same index has the published alias (<alias>-published) with the filter `status: published`, through which the store
 * reads (docs/features/admin-queries/spec.md, D13): a search of that alias never sees a draft. A new index of the alias has
 * it from the start, and {@see activate()} moves it together with the alias in one request, so no reader sees the two
 * aliases on different indexes. {@see setup()} adds it to an index that has the alias but not the published alias.
 */
final readonly class ElasticsearchSearchIndexMaintenance implements SearchIndexMaintenance
{
    /** The wait in the queue of the master and the wait for the new state on the nodes; together below the long timeout of the client. */
    private const string ALIAS_SWITCH_MASTER_TIMEOUT = '10s';
    private const string ALIAS_SWITCH_ACK_TIMEOUT = '10s';
    private const int WRITE_ATTEMPTS = 5;
    private const string REBUILD_ALIAS_SUFFIX = '-rebuild';
    private const string PUBLISHED_ALIAS_SUFFIX = '-published';

    /**
     * @param (\Closure(int): void)|null $sleeper          waits the given number of milliseconds between the attempts of a
     *                                                     bulk write; null really sleeps
     * @param int                        $retryBaseDelayMs the wait after the first failed attempt, doubled after each next one
     */
    public function __construct(
        private Client $client,
        private Client $longRequestClient,
        private ProductIndexDefinition $definition,
        private string $alias,
        private ?\Closure $sleeper = null,
        private int $retryBaseDelayMs = 1000,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The alias of the index a rebuild fills, for the single writes made while it runs.
     */
    public static function rebuildAliasOf(string $alias): string
    {
        return $alias.self::REBUILD_ALIAS_SUFFIX;
    }

    /**
     * The alias of the same index with the filter of the published products, the only one the store reads.
     */
    public static function publishedAliasOf(string $alias): string
    {
        return $alias.self::PUBLISHED_ALIAS_SUFFIX;
    }

    public function setup(): SetupResult
    {
        // Under the lock no rebuild runs, so a rebuild alias is the leftover of one that ended without taking it off.
        $this->removeRebuildAlias();
        $targets = $this->aliasTargets();

        if ([] === $targets) {
            if ($this->indexExists($this->alias)) {
                throw new SearchIndexError(\sprintf('A plain index named "%s" exists where the alias should be. It is not managed by the application: delete it, then run catalog:search-index:setup again.', $this->alias));
            }

            $created = $this->create(forRebuild: false);
            // The new index brought the published alias, so one left on another index would make the store read two.
            $this->ensurePublishedAlias($created);

            return new SetupResult($this->orphans([$created]));
        }

        if (1 !== \count($targets)) {
            throw new SearchIndexError(\sprintf('The alias "%s" points to %d indexes (%s); it must point to exactly one. Remove the alias from all but one of them with the _aliases API.', $this->alias, \count($targets), implode(', ', $targets)));
        }

        $shards = $this->applyRefreshInterval($targets[0]);
        $this->ensurePublishedAlias($targets[0]);

        // An index of another number of shards is as outdated as one of another definition: it stays behind the alias; only
        // catalog:reindex replaces it, with an index of the shards of the definition.
        return new SetupResult(
            $this->orphans($targets),
            ProductIndexDefinition::SHARDS === $shards && $this->isCurrent($targets[0]) ? null : $targets[0],
        );
    }

    public function recreate(): void
    {
        $actions = [];
        foreach ([$this->alias, self::publishedAliasOf($this->alias)] as $alias) {
            $targets = $this->targetsOf($alias);
            if ([] !== $targets) {
                $actions[] = ['remove' => ['indices' => $targets, 'alias' => $alias]];
            }
        }
        if ([] !== $actions) {
            $this->request('remove alias', fn () => $this->client->indices()->updateAliases(['body' => ['actions' => $actions]]));
        }

        $indexes = $this->orphans([]);
        if ([] !== $indexes) {
            // Explicit names: wildcard deletion is disabled by default (action.destructive_requires_name).
            $this->request('delete indexes', fn () => $this->longRequestClient->indices()->delete(['index' => implode(',', $indexes)]));
        }

        $this->create(forRebuild: false);
    }

    public function activeIndex(): string
    {
        $targets = $this->aliasTargets();
        if (1 !== \count($targets)) {
            throw new SearchIndexError(\sprintf('The alias "%s" must point to exactly one index, it points to %d. Run catalog:search-index:setup.', $this->alias, \count($targets)));
        }

        return $targets[0];
    }

    public function createIndex(): string
    {
        $this->removeRebuildAlias();

        return $this->create(forRebuild: true);
    }

    public function write(string $index, array $documents): BulkResult
    {
        $indexed = $stale = $permanent = $transient = [];
        $pending = $documents;
        for ($attempt = 1; [] !== $pending; ++$attempt) {
            try {
                $result = $this->writeOnce($index, $pending);
            } catch (SearchUnavailable $e) {
                if ($attempt >= self::WRITE_ATTEMPTS) {
                    throw new SearchUnavailable(\sprintf('%s (after %d attempts)', $e->getMessage(), $attempt), 0, $e);
                }
                $this->waitBeforeRetry($index, $attempt, \count($pending), $e->getMessage());

                continue;
            }

            $indexed = [...$indexed, ...$result->indexed];
            $stale = [...$stale, ...$result->stale];
            $permanent += $result->permanentFailures;
            $transient = $result->transientFailures;
            // A rebuild ends on the first permanent item, so retrying the rest would only delay the error. A stale item
            // is correct: a single write through the rebuild alias was newer.
            if ([] === $transient || [] !== $permanent) {
                break;
            }
            if ($attempt >= self::WRITE_ATTEMPTS) {
                $transient = array_map(static fn (string $reason): string => \sprintf('%s (after %d attempts)', $reason, $attempt), $transient);
                break;
            }

            $pending = array_values(array_filter($pending, static fn (ProductDocument $document): bool => \array_key_exists($document->id, $transient)));
            $this->waitBeforeRetry($index, $attempt, \count($pending), $result->describeProblems());
        }

        return new BulkResult($indexed, $stale, $transient, $permanent);
    }

    /**
     * @param list<ProductDocument> $documents
     */
    private function writeOnce(string $index, array $documents): BulkResult
    {
        $body = [];
        foreach ($documents as $document) {
            $body[] = ['index' => ['_index' => $index, '_id' => $document->id, 'version' => $document->version, 'version_type' => 'external_gte']];
            $body[] = ProductIndexDefinition::source($document);
        }
        $items = $this->request('bulk write', fn () => $this->longRequestClient->bulk(['body' => $body]))->asArray()['items'] ?? null;
        if (!\is_array($items) || \count($items) !== \count($documents)) {
            throw new SearchIndexError(\sprintf('The bulk response for "%s" does not have one item per document.', $index));
        }

        $indexed = $stale = [];
        $transient = $permanent = [];
        foreach (array_values($items) as $position => $item) {
            $id = $documents[$position]->id;
            $result = self::at($item, 'index');
            $status = self::at($result, 'status');
            $error = self::at($result, 'error');
            match (true) {
                !\is_int($status) => $permanent[$id] = 'no status in the bulk response',
                $status < 300 => $indexed[] = $id,
                409 === $status => $stale[] = $id,
                ElasticsearchErrorClassifier::isTransient($status, ElasticsearchErrorClassifier::errorType($error)) => $transient[$id] = ElasticsearchErrorClassifier::describe($error),
                default => $permanent[$id] = ElasticsearchErrorClassifier::describe($error),
            };
        }

        return new BulkResult($indexed, $stale, $transient, $permanent);
    }

    private function waitBeforeRetry(string $index, int $failedAttempt, int $pendingDocuments, string $problem): void
    {
        $delay = $this->retryBaseDelayMs * 2 ** ($failedAttempt - 1);
        $this->logger->warning('Retrying a bulk write to the search index.', [
            'index' => $index,
            'failed_attempt' => $failedAttempt,
            'documents' => $pendingDocuments,
            'delay_ms' => $delay,
            'problem' => $problem,
        ]);
        null === $this->sleeper ? usleep($delay * 1000) : ($this->sleeper)($delay);
    }

    public function verify(string $index, int $expectedDocuments): void
    {
        if (!$this->indexExists($index)) {
            throw new SearchIndexError(\sprintf('The index "%s" does not exist.', $index));
        }

        // An index created for a rebuild was filled without refreshes; the interval of the configuration is set before the
        // explicit refresh, so what the first listing reads is what the rebuild wrote.
        $this->setRefreshInterval($index);
        $this->request('refresh index', fn () => $this->longRequestClient->indices()->refresh(['index' => $index]));

        // Healthy: every primary shard assigned (yellow or green). A timed-out wait answers 408.
        $health = $this->request('check index health', fn () => $this->client->cluster()->health([
            'index' => $index,
            'wait_for_status' => 'yellow',
            'timeout' => '1s',
        ]), [408])->asArray();
        if (true === ($health['timed_out'] ?? true) || !\in_array($health['status'] ?? null, ['yellow', 'green'], true)) {
            throw new SearchIndexError(\sprintf('The index "%s" has unassigned primary shards.', $index));
        }

        $count = $this->request('count documents', fn () => $this->client->count(['index' => $index]))->asArray()['count'] ?? null;
        if ($count !== $expectedDocuments) {
            throw new SearchIndexError(\sprintf('The index "%s" holds %s documents, %d were written.', $index, \is_int($count) ? (string) $count : 'an unknown number of', $expectedDocuments));
        }

        $this->assertCurrentDefinition($index);
    }

    public function activate(string $index, string $expectedCurrent): ActivationResult
    {
        try {
            $targets = $this->aliasTargets();
        } catch (SearchUnavailable|SearchIndexError) {
            return ActivationResult::NotActivated;
        }
        // Elasticsearch has no compare-and-swap for aliases. The rebuild lock, this check of the exact target and
        // the must_exist remove in the same atomic request together stand in for it.
        if ([$expectedCurrent] !== $targets) {
            return ActivationResult::NotActivated;
        }

        // Only an answer of Elasticsearch that refuses the request (4xx) proves that the switch will not happen. After a
        // timeout, a lost connection, a 5xx or `acknowledged: false` the master may still be applying it: master_timeout
        // bounds the wait in its queue, not the write of the new cluster state, which takes seconds on a slow disk.
        $refused = false;
        try {
            $this->request('switch alias', fn () => $this->longRequestClient->indices()->updateAliases([
                'master_timeout' => self::ALIAS_SWITCH_MASTER_TIMEOUT,
                'timeout' => self::ALIAS_SWITCH_ACK_TIMEOUT,
                'body' => ['actions' => [
                    ['remove' => ['index' => $expectedCurrent, 'alias' => $this->alias, 'must_exist' => true]],
                    ['add' => ['index' => $index, 'alias' => $this->alias]],
                    // The published alias moves with the alias, in the same request. Without must_exist: an index
                    // that never had it (one built before the alias existed) does not stop the switch.
                    ['remove' => ['index' => $expectedCurrent, 'alias' => self::publishedAliasOf($this->alias)]],
                    ['add' => ['index' => $index, 'alias' => self::publishedAliasOf($this->alias), 'filter' => self::publishedFilter()]],
                    // Without must_exist: a missing rebuild alias does not stop the switch.
                    ['remove' => ['index' => $index, 'alias' => self::rebuildAliasOf($this->alias)]],
                ]],
            ]));
        } catch (SearchUnavailable|SearchIndexError $e) {
            $refused = $e->getPrevious() instanceof ClientResponseException;
        }

        try {
            $targets = $this->aliasTargets();
        } catch (SearchUnavailable|SearchIndexError) {
            return ActivationResult::Unknown;
        }

        // The previous index read back after an unresolved switch is not a failed switch: the caller would delete the new
        // index, and a deletion queued behind the switch deletes the index that has just become the active one.
        return match (true) {
            [$index] === $targets => ActivationResult::Activated,
            $refused && [$expectedCurrent] === $targets => ActivationResult::NotActivated,
            default => ActivationResult::Unknown,
        };
    }

    public function deleteIndex(string $index): void
    {
        if (!str_starts_with($index, $this->alias.'_')) {
            throw new SearchIndexError(\sprintf('Refusing to delete "%s": it is not an index of the alias "%s".', $index, $this->alias));
        }
        // Fails when the alias cannot be read: an index the alias might point to is never deleted.
        if (\in_array($index, $this->aliasTargets(), true)) {
            throw new SearchIndexError(\sprintf('Refusing to delete "%s": the alias "%s" points to it.', $index, $this->alias));
        }
        // The store reads through the published alias, so an index behind it is not deleted whatever the alias says.
        if (\in_array($index, $this->targetsOf(self::publishedAliasOf($this->alias)), true)) {
            throw new SearchIndexError(\sprintf('Refusing to delete "%s": the alias "%s" points to it.', $index, self::publishedAliasOf($this->alias)));
        }

        // A missing index counts as deleted, so a repeated deletion (a retried finalization) succeeds.
        $this->request('delete index', fn () => $this->longRequestClient->indices()->delete(['index' => $index]), [404]);
    }

    /**
     * Takes the rebuild alias off every index (left by a rebuild that crashed or whose index could not be deleted).
     */
    private function removeRebuildAlias(): void
    {
        $rebuildAlias = self::rebuildAliasOf($this->alias);
        $orphaned = $this->targetsOf($rebuildAlias);
        if ([] !== $orphaned) {
            $this->request('remove rebuild alias', fn () => $this->client->indices()->updateAliases(['body' => [
                'actions' => [['remove' => ['indices' => $orphaned, 'alias' => $rebuildAlias]]],
            ]]));
        }
    }

    /**
     * @param bool $forRebuild true: the index of a rebuild, with the rebuild alias and the refresh disabled;
     *                         false: the index of the alias
     */
    private function create(bool $forRebuild): string
    {
        $index = \sprintf(
            '%s_%s_%s',
            $this->alias,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('YmdHisv'),
            bin2hex(random_bytes(3)),
        );
        $body = $this->definition->body();
        // The index and its aliases appear together, in one request. The index of a rebuild gets the alias and the
        // published alias only when activate() switches them.
        if ($forRebuild) {
            $body['aliases'] = [self::rebuildAliasOf($this->alias) => new \stdClass()];
            // A rebuild fills the index in one go; verify() sets the interval of the configuration.
            $body['settings']['refresh_interval'] = '-1';
        } else {
            $body['aliases'] = [
                $this->alias => new \stdClass(),
                self::publishedAliasOf($this->alias) => ['filter' => self::publishedFilter()],
            ];
        }

        $this->request('create index', fn () => $this->longRequestClient->indices()->create(['index' => $index, 'body' => $body]));

        return $index;
    }

    /**
     * @return array{term: array{status: string}}
     */
    private static function publishedFilter(): array
    {
        return ['term' => ['status' => ProductStatus::Published->value]];
    }

    /**
     * The published alias on the index of the alias and on no other, with the filter of the published products: an index
     * built before the alias existed gets it, so the store keeps reading until the next rebuild, and an alias without the
     * filter or with another one (it would show drafts) is corrected. One request, so no reader sees it on two indexes or none.
     */
    private function ensurePublishedAlias(string $index): void
    {
        $published = self::publishedAliasOf($this->alias);
        $response = $this->request('read published alias', fn () => $this->client->indices()->getAlias(['name' => $published]), [404]);
        $targets = [];
        $filterIsRight = false;
        if (404 !== $response->getStatusCode()) {
            $state = $response->asArray();
            $targets = array_map(strval(...), array_keys($state));
            sort($targets);
            // The filter as it was given to Elasticsearch: it returns it as it is.
            $filterIsRight = self::publishedFilter() === self::at($state, $index, 'aliases', $published, 'filter');
        }
        if ([$index] === $targets && $filterIsRight) {
            return;
        }

        $actions = [];
        $others = array_values(array_diff($targets, [$index]));
        if ([] !== $others) {
            $actions[] = ['remove' => ['indices' => $others, 'alias' => $published]];
        }
        // Replaced as a whole: an add of an alias that exists keeps no part of the old filter.
        $actions[] = ['remove' => ['index' => $index, 'alias' => $published]];
        $actions[] = ['add' => ['index' => $index, 'alias' => $published, 'filter' => self::publishedFilter()]];
        $this->request('add published alias', fn () => $this->client->indices()->updateAliases(['body' => ['actions' => $actions]]));
    }

    private function setRefreshInterval(string $index): void
    {
        $this->request('set refresh interval', fn () => $this->longRequestClient->indices()->putSettings([
            'index' => $index,
            'body' => ['index' => ['refresh_interval' => $this->definition->refreshInterval()]],
        ]));
    }

    /**
     * The refresh interval is a dynamic setting, so an index that exists gets the one of the configuration without a rebuild.
     *
     * @return int|null the primary shards of the index (read with the interval), null when Elasticsearch did not say
     */
    private function applyRefreshInterval(string $index): ?int
    {
        $settings = $this->request('read refresh interval', fn () => $this->client->indices()->getSettings([
            'index' => $index,
            'name' => 'index.refresh_interval,index.number_of_shards',
        ]))->asArray();

        if (self::at($settings, $index, 'settings', 'index', 'refresh_interval') !== $this->definition->refreshInterval()) {
            $this->setRefreshInterval($index);
        }

        $shards = self::at($settings, $index, 'settings', 'index', 'number_of_shards');

        return \is_string($shards) && ctype_digit($shards) ? (int) $shards : null;
    }

    /**
     * @return list<string> the indexes the alias points to, sorted; empty when there is no such alias
     */
    private function aliasTargets(): array
    {
        return $this->targetsOf($this->alias);
    }

    /**
     * @return list<string> the indexes the alias points to, sorted; empty when there is no such alias
     */
    private function targetsOf(string $alias): array
    {
        $response = $this->request('read alias', fn () => $this->client->indices()->getAlias(['name' => $alias]), [404]);
        if (404 === $response->getStatusCode()) {
            return [];
        }

        $targets = array_map(strval(...), array_keys($response->asArray()));
        sort($targets);

        return $targets;
    }

    /**
     * @param list<string> $active
     *
     * @return list<string> indexes named <alias>_* other than $active, sorted
     */
    private function orphans(array $active): array
    {
        $response = $this->request('list indexes', fn () => $this->client->cat()->indices([
            'index' => $this->alias.'_*',
            'h' => 'index',
            'format' => 'json',
            'expand_wildcards' => 'all',
        ]));

        $orphans = [];
        foreach ($response->asArray() as $row) {
            if (\is_array($row) && \is_string($row['index'] ?? null) && !\in_array($row['index'], $active, true)) {
                $orphans[] = $row['index'];
            }
        }
        sort($orphans);

        return $orphans;
    }

    private function indexExists(string $index): bool
    {
        // HEAD responses never throw, so the status is checked here: anything but 200 or 404 is a failure.
        $response = $this->request('check index', fn () => $this->client->indices()->exists(['index' => $index]));
        $status = $response->getStatusCode();

        return match (true) {
            200 === $status => true,
            404 === $status => false,
            ElasticsearchErrorClassifier::isTransient($status, null) => throw new SearchUnavailable(\sprintf('Elasticsearch answered %d when checking "%s".', $status, $index)),
            default => throw new SearchIndexError(\sprintf('Elasticsearch answered %d when checking "%s".', $status, $index)),
        };
    }

    public function isCurrent(string $index): bool
    {
        $response = $this->request('read mapping', fn () => $this->client->indices()->getMapping(['index' => $index]), [404]);

        return 404 !== $response->getStatusCode()
            && ProductIndexDefinition::isCurrent(self::at($response->asArray(), $index, 'mappings', '_meta'));
    }

    private function assertCurrentDefinition(string $index): void
    {
        if (!$this->isCurrent($index)) {
            throw new SearchIndexError(\sprintf('The index "%s" was built from another index definition or document version. Run catalog:reindex to rebuild it with the current one.', $index));
        }
    }

    /**
     * The value at the nested keys of a decoded response, null when any level is missing.
     */
    private static function at(mixed $data, string ...$keys): mixed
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
     * @param \Closure(): mixed $send
     * @param list<int>         $acceptedStatuses
     */
    private function request(string $operation, \Closure $send, array $acceptedStatuses = []): Elasticsearch
    {
        return ElasticsearchErrorClassifier::request($operation, $send, $acceptedStatuses);
    }
}
