<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ActivationResult;
use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SearchIndexSwitch;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Tests\Support\Search\LateAliasSwitchHttpClient;
use App\Tests\Support\Search\ResponseDroppingHttpClient;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\TestCase;

final class SearchIndexMaintenanceTest extends TestCase
{
    use UsesTemporarySearchAlias;

    private string $current;

    /**
     * Every alias of an index, sorted.
     *
     * @return list<string>
     */
    private function aliasesOf(string $index): array
    {
        $response = self::esClient()->indices()->getAlias(['index' => $index]);
        \assert($response instanceof Elasticsearch);
        $aliasesOfTheIndex = self::esValue($response->asArray(), $index, 'aliases');
        $aliases = array_map(strval(...), array_keys(\is_array($aliasesOfTheIndex) ? $aliasesOfTheIndex : []));
        sort($aliases);

        return $aliases;
    }

    protected function setUp(): void
    {
        $this->maintenance()->setup();
        $this->current = $this->maintenance()->activeIndex();
    }

    public function testActivateSwitchesTheAliasToTheNewIndexAndKeepsThePreviousOne(): void
    {
        $new = $this->maintenance()->createIndex();

        self::assertSame(ActivationResult::Activated, $this->maintenance()->activate($new, $this->current));

        self::assertSame([$new], $this->aliasTargets());
        self::assertTrue($this->indexExists($this->current));
    }

    public function testActivateSwitchesTheAliasAndThePublishedAliasInOneRequest(): void
    {
        $new = $this->maintenance()->createIndex();
        $http = new RecordingHttpClient(self::clientFactory()->httpClient(30.0));

        self::assertSame(ActivationResult::Activated, $this->maintenance(longHttpClient: $http)->activate($new, $this->current));

        // One request, so one cluster state: no reader sees the alias on the new index and the published alias on the old one.
        $switches = $http->aliasRequests();
        self::assertCount(1, $switches);
        $actions = $switches[0]['actions'] ?? null;
        self::assertIsArray($actions);
        self::assertContains(['remove' => ['index' => $this->current, 'alias' => $this->alias().'-published']], $actions);
        self::assertContains(['add' => ['index' => $new, 'alias' => $this->alias().'-published', 'filter' => ['term' => ['status' => 'published']]]], $actions);
        self::assertSame([$new], $this->aliasTargets());
        self::assertSame([$new], $this->publishedAliasTargets());
        self::assertSame(['term' => ['status' => 'published']], $this->publishedAliasFilter($new));
        self::assertSame([], $this->aliasesOf($this->current), 'The previous index has no alias left.');
        self::assertSame([$this->alias(), $this->alias().'-published'], $this->aliasesOf($new));
    }

    public function testAnIndexCreatedForARebuildHasOnlyTheRebuildAliasUntilItIsActivated(): void
    {
        $new = $this->maintenance()->createIndex();

        self::assertSame([$this->alias().'-rebuild'], $this->aliasesOf($new));
        self::assertSame([$this->current], $this->publishedAliasTargets());
    }

    public function testANotActivatedSwitchChangesNeitherAlias(): void
    {
        $other = $this->maintenance()->createIndex();
        $new = $this->maintenance()->createIndex();

        self::assertSame(ActivationResult::NotActivated, $this->maintenance()->activate($new, $other));

        self::assertSame([$this->current], $this->aliasTargets());
        self::assertSame([$this->current], $this->publishedAliasTargets());
    }

    public function testActivateWhenTheAliasPointsElsewhereIsNotActivatedAndChangesNothing(): void
    {
        $other = $this->maintenance()->createIndex();
        $new = $this->maintenance()->createIndex();

        self::assertSame(ActivationResult::NotActivated, $this->maintenance()->activate($new, $other));

        self::assertSame([$this->current], $this->aliasTargets());
    }

    public function testTheWaitsOfTheAliasSwitchEndBeforeTheClientGivesUp(): void
    {
        // The switch goes through the client of the long requests (30 s): the wait in the queue of the master and the wait
        // for the acknowledgement leave it a third of that time to write the cluster state on a slow disk.
        $new = $this->maintenance()->createIndex();
        $http = new RecordingHttpClient(self::clientFactory()->httpClient(30.0));

        self::assertSame(ActivationResult::Activated, $this->maintenance(longHttpClient: $http)->activate($new, $this->current));

        $switches = $http->aliasSwitches();
        self::assertCount(1, $switches);
        parse_str($switches[0]->getUri()->getQuery(), $query);
        self::assertSame('10s', $query['master_timeout'] ?? null);
        self::assertSame('10s', $query['timeout'] ?? null);
    }

    /**
     * The client gives up while the master still applies the switch: the alias read back is on the previous index and moves
     * to the new one later. Deleting the new index then would delete the active one and leave the alias on no index.
     */
    public function testASwitchAppliedAfterTheReadBackIsUnknownAndTheNewIndexIsNotDeleted(): void
    {
        $new = $this->maintenance()->createIndex();
        $http = new LateAliasSwitchHttpClient(self::clientFactory()->httpClient(30.0));

        $report = new SearchIndexSwitch($this->maintenance($http, longHttpClient: $http))->activate($new, $this->current, 0);
        $http->applySwitch();

        self::assertSame(ActivationResult::Unknown, $report->outcome);
        self::assertSame([$new], $this->aliasTargets());
        self::assertSame([$new], $this->publishedAliasTargets());
        self::assertTrue($this->indexExists($this->current));
    }

    public function testASwitchThatElasticsearchRefusesIsNotActivated(): void
    {
        // A 4xx answer (here: the new index does not exist) proves that the alias stays, unlike a timeout.
        $missing = $this->alias().'_missing';

        self::assertSame(ActivationResult::NotActivated, $this->maintenance()->activate($missing, $this->current));

        self::assertSame([$this->current], $this->aliasTargets());
        self::assertSame([$this->current], $this->publishedAliasTargets());
    }

    public function testCreateIndexGivesTheNewIndexTheRebuildAliasAndTakesItOffEveryOtherIndex(): void
    {
        // An index left by a rebuild that crashed keeps the rebuild alias until the next rebuild creates its index.
        $orphan = $this->maintenance()->createIndex();
        self::assertSame([$orphan], $this->rebuildAliasTargets());

        $new = $this->maintenance()->createIndex();

        self::assertSame([$new], $this->rebuildAliasTargets());
        self::assertTrue($this->indexExists($orphan), 'The orphaned index was deleted.');
        self::assertSame([$this->current], $this->aliasTargets());
    }

    public function testActivateTakesTheRebuildAliasOffInTheRequestThatSwitchesTheAlias(): void
    {
        $new = $this->maintenance()->createIndex();
        $http = new RecordingHttpClient(self::clientFactory()->httpClient(30.0));

        self::assertSame(ActivationResult::Activated, $this->maintenance(longHttpClient: $http)->activate($new, $this->current));

        self::assertSame([$new], $this->aliasTargets());
        self::assertSame([], $this->rebuildAliasTargets());
        $switches = $http->aliasRequests();
        self::assertCount(1, $switches);
        $actions = $switches[0]['actions'] ?? null;
        self::assertIsArray($actions);
        self::assertContains(['remove' => ['index' => $new, 'alias' => $this->alias().'-rebuild']], $actions);
    }

    public function testActivateOfAnIndexWithoutTheRebuildAliasSwitchesTheAlias(): void
    {
        $new = $this->maintenance()->createIndex();
        self::esClient()->indices()->deleteAlias(['index' => $new, 'name' => $this->alias().'-rebuild']);

        self::assertSame(ActivationResult::Activated, $this->maintenance()->activate($new, $this->current));

        self::assertSame([$new], $this->aliasTargets());
    }

    public function testANotActivatedSwitchKeepsTheRebuildAlias(): void
    {
        $other = $this->maintenance()->createIndex();
        $new = $this->maintenance()->createIndex();

        self::assertSame(ActivationResult::NotActivated, $this->maintenance()->activate($new, $other));

        self::assertSame([$new], $this->rebuildAliasTargets());
    }

    public function testDeletingTheNewIndexTakesTheRebuildAliasWithIt(): void
    {
        $new = $this->maintenance()->createIndex();

        $this->maintenance()->deleteIndex($new);

        self::assertSame([], $this->rebuildAliasTargets());
    }

    public function testDroppedResponseOfAnExecutedSwitchIsActivatedAfterReadingTheState(): void
    {
        $new = $this->maintenance()->createIndex();
        $http = ResponseDroppingHttpClient::aliasSwitches(self::clientFactory()->httpClient(30.0));

        self::assertSame(ActivationResult::Activated, $this->maintenance(longHttpClient: $http)->activate($new, $this->current));

        self::assertSame(1, $http->dropped);
        self::assertSame([$new], $this->aliasTargets());
        self::assertTrue($this->indexExists($new));
    }

    public function testUnreadableStateAfterADroppedResponseIsUnknown(): void
    {
        $new = $this->maintenance()->createIndex();
        $http = ResponseDroppingHttpClient::aliasSwitches(self::clientFactory()->httpClient(30.0), dropEverythingAfter: true);

        self::assertSame(ActivationResult::Unknown, $this->maintenance($http, longHttpClient: $http)->activate($new, $this->current));

        self::assertTrue($this->indexExists($new));
        self::assertTrue($this->indexExists($this->current));
    }

    public function testDeleteIndexRefusesTheAliasTarget(): void
    {
        try {
            $this->maintenance()->deleteIndex($this->current);
            self::fail('The alias target was deleted.');
        } catch (SearchIndexError) {
        }

        self::assertSame([$this->current], $this->aliasTargets());
    }

    public function testDeleteIndexRefusesAnIndexThatTheStoreReadsThroughThePublishedAlias(): void
    {
        // Whatever the state of the alias itself, an index behind the published alias is read by the store.
        $orphan = $this->maintenance()->createIndex();
        self::esClient()->indices()->updateAliases(['body' => ['actions' => [
            ['add' => ['index' => $orphan, 'alias' => $this->alias().'-published', 'filter' => ['term' => ['status' => 'published']]]],
        ]]]);

        try {
            $this->maintenance()->deleteIndex($orphan);
            self::fail('An index of the published alias was deleted.');
        } catch (SearchIndexError $e) {
            self::assertStringContainsString('-published', $e->getMessage());
        }

        self::assertTrue($this->indexExists($orphan));
    }

    public function testDeleteIndexRefusesAnIndexOfAnotherAlias(): void
    {
        $this->expectException(SearchIndexError::class);

        $this->maintenance()->deleteIndex('products');
    }

    public function testDeleteIndexDeletesAnIndexTheAliasDoesNotPointTo(): void
    {
        $orphan = $this->maintenance()->createIndex();

        $this->maintenance()->deleteIndex($orphan);

        self::assertFalse($this->indexExists($orphan));
    }

    public function testVerifyAcceptsTheExpectedState(): void
    {
        $new = $this->maintenance()->createIndex();
        $this->maintenance()->write($new, [self::document('0198a1f0-0000-7000-8000-000000000001')]);

        $this->maintenance()->verify($new, 1);

        $this->addToAssertionCount(1);
    }

    public function testVerifyRejectsAnotherDocumentCount(): void
    {
        $new = $this->maintenance()->createIndex();
        $this->maintenance()->write($new, [self::document('0198a1f0-0000-7000-8000-000000000001')]);

        $this->expectException(SearchIndexError::class);
        $this->expectExceptionMessage('documents');

        $this->maintenance()->verify($new, 2);
    }

    public function testVerifyRejectsAnotherDefinitionHash(): void
    {
        $new = $this->maintenance()->createIndex();
        self::esClient()->indices()->putMapping(['index' => $new, 'body' => ['_meta' => ['definition_hash' => 'another']]]);

        $this->expectException(SearchIndexError::class);
        $this->expectExceptionMessage('definition');

        $this->maintenance()->verify($new, 0);
    }

    public function testVerifyRejectsAnotherDocumentVersion(): void
    {
        $new = $this->maintenance()->createIndex();
        IndexMeta::setDocumentVersion(self::esClient(), $new, ProductIndexDefinition::DOCUMENT_VERSION + 1);

        $this->expectException(SearchIndexError::class);
        $this->expectExceptionMessage('document version');

        $this->maintenance()->verify($new, 0);
    }

    public function testVerifyRejectsAnIndexCreatedBeforeTheDocumentVersionExistedAsVersionOne(): void
    {
        // An index without _meta.document_version holds the documents of version 1, not those of this code (version 2).
        $new = $this->maintenance()->createIndex();
        IndexMeta::setDocumentVersion(self::esClient(), $new, null);

        $this->expectException(SearchIndexError::class);
        $this->expectExceptionMessage('document version');

        $this->maintenance()->verify($new, 0);
    }

    public function testVerifyRejectsAMissingIndex(): void
    {
        $this->expectException(SearchIndexError::class);

        $this->maintenance()->verify($this->alias().'_missing', 0);
    }

    public function testVerifyAcceptsAnIndexWhosePrimariesAreAssigned(): void
    {
        // Healthy means every primary shard is assigned (yellow or green). A replica cannot be assigned on this
        // single node, so this index stays yellow; a red index needs a lost primary, which a test cannot cause.
        $definition = new ProductIndexDefinition(1);
        $new = $this->maintenance(definition: $definition)->createIndex();

        $this->maintenance(definition: $definition)->verify($new, 0);

        $this->addToAssertionCount(1);
    }

    private static function document(string $id): ProductDocument
    {
        return new ProductDocument($id, 1, 'Name', crc32($id), '', 'c', 'c', ['c'], ['c'], null, [], [], null, ProductStatus::Published);
    }
}
