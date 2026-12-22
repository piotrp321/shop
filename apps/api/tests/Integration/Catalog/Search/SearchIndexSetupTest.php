<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Port\SearchRebuildRuns;
use App\Catalog\Application\Search\AsyncProductSearchIndexRebuild;
use App\Catalog\Application\Search\SearchIndexError;
use App\Catalog\Application\Search\SetupResult;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresSearchIndexRebuildLock;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use App\Catalog\UI\Console\SetupSearchIndexCommand;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Elastic\Elasticsearch\Response\Elasticsearch;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SearchIndexSetupTest extends KernelTestCase
{
    use UsesTemporarySearchAlias;

    public function testSetupCreatesTheAliasAndOneIndexThenChangesNothing(): void
    {
        self::assertEquals(new SetupResult(), $this->maintenance()->setup());

        $targets = $this->aliasTargets();
        self::assertCount(1, $targets);
        self::assertMatchesRegularExpression('/^'.preg_quote($this->alias(), '/').'_\d{17}_[0-9a-f]{6}$/', $targets[0]);
        self::assertSame(new ProductIndexDefinition(0)->hash(), $this->definitionHash($targets[0]));

        self::assertEquals(new SetupResult(), $this->maintenance()->setup());

        self::assertSame($targets, $this->aliasTargets());
        self::assertSame($targets, $this->aliasIndexes());
    }

    public function testSetupGivesTheIndexThePublishedAliasWithTheFilterOfPublishedProducts(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();

        self::assertSame([$index], $this->publishedAliasTargets());
        self::assertSame(['term' => ['status' => 'published']], $this->publishedAliasFilter($index));
    }

    public function testSetupAddsThePublishedAliasToAnIndexOfTheAliasThatHasNone(): void
    {
        // An index created before the published alias existed: the store keeps reading until the next rebuild.
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        self::esClient()->indices()->deleteAlias(['index' => $index, 'name' => $this->alias().'-published']);
        self::assertSame([], $this->publishedAliasTargets());

        $this->maintenance()->setup();

        self::assertSame([$index], $this->publishedAliasTargets());
        self::assertSame(['term' => ['status' => 'published']], $this->publishedAliasFilter($index));
        self::assertSame([$index], $this->aliasTargets());
    }

    public function testSetupMovesAPublishedAliasThatLeftTheIndexOfTheAliasBack(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        $other = $this->maintenance()->createIndex();
        self::esClient()->indices()->updateAliases(['body' => ['actions' => [
            ['remove' => ['index' => $index, 'alias' => $this->alias().'-published']],
            ['add' => ['index' => $other, 'alias' => $this->alias().'-published', 'filter' => ['term' => ['status' => 'published']]]],
        ]]]);

        $this->maintenance()->setup();

        self::assertSame([$index], $this->publishedAliasTargets());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function wrongFiltersOfThePublishedAlias(): iterable
    {
        yield 'no filter' => [null];
        yield 'the filter of the drafts' => [['term' => ['status' => 'draft']]];
        yield 'a filter that matches everything' => [['match_all' => new \stdClass()]];
    }

    /**
     * @param array<string, mixed>|null $filter
     */
    #[DataProvider('wrongFiltersOfThePublishedAlias')]
    public function testSetupCorrectsAPublishedAliasWithoutTheFilterOfPublishedProducts(?array $filter): void
    {
        // The store reads through this alias: without the filter of the published products it would show drafts.
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        self::esClient()->indices()->updateAliases(['body' => ['actions' => [
            ['remove' => ['index' => $index, 'alias' => $this->alias().'-published']],
            ['add' => ['index' => $index, 'alias' => $this->alias().'-published', ...(null === $filter ? [] : ['filter' => $filter])]],
        ]]]);

        $this->maintenance()->setup();

        self::assertSame([$index], $this->publishedAliasTargets());
        self::assertSame(['term' => ['status' => 'published']], $this->publishedAliasFilter($index));
    }

    public function testSetupThatCreatesTheIndexTakesAPublishedAliasLeftOnAnotherIndexOffIt(): void
    {
        // No alias, but a published alias on an index of a rebuild that crashed: the store must never read two indexes.
        $left = $this->maintenance()->createIndex();
        self::esClient()->indices()->updateAliases(['body' => ['actions' => [
            ['add' => ['index' => $left, 'alias' => $this->alias().'-published', 'filter' => ['term' => ['status' => 'published']]]],
        ]]]);

        $this->maintenance()->setup();

        $targets = $this->aliasTargets();
        self::assertCount(1, $targets);
        self::assertNotSame($left, $targets[0]);
        self::assertSame($targets, $this->publishedAliasTargets());
    }

    public function testPlainIndexNamedLikeTheAliasFailsWithoutChanges(): void
    {
        self::esClient()->indices()->create(['index' => $this->alias()]);

        $this->assertSetupFails('plain index');

        self::assertTrue($this->indexExists($this->alias()));
        self::assertSame([], $this->aliasIndexes());
    }

    public function testAliasOnTwoIndexesFailsWithoutChanges(): void
    {
        $this->maintenance()->setup();
        $second = $this->maintenance()->createIndex();
        self::esClient()->indices()->putAlias(['index' => $second, 'name' => $this->alias()]);
        $before = $this->aliasTargets();
        self::assertCount(2, $before);

        $this->assertSetupFails('2 indexes');

        self::assertSame($before, $this->aliasTargets());
    }

    public function testIndexFromAnotherDefinitionIsLeftAloneWithoutFailing(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        $this->markAsBuiltFromAnotherDefinition($index);

        $result = $this->maintenance()->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame([], $result->orphans);
        self::assertSame([$index], $this->aliasTargets());
        self::assertSame([$index], $this->aliasIndexes());
        self::assertSame('another', $this->definitionHash($index));
    }

    public function testIndexOfAnotherDocumentVersionIsReportedAsOutdatedAndLeftAlone(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        IndexMeta::setDocumentVersion(self::esClient(), $index, ProductIndexDefinition::DOCUMENT_VERSION + 1);

        $result = $this->maintenance()->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame([$index], $this->aliasTargets());
    }

    public function testIndexCreatedBeforeTheDocumentVersionExistedHoldsVersionOneSoItIsReportedAsOutdatedAndLeftAlone(): void
    {
        // Without _meta.document_version the index holds the documents of version 1; this code writes version 2.
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        IndexMeta::setDocumentVersion(self::esClient(), $index, null);

        $result = $this->maintenance()->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame([$index], $this->aliasTargets());
    }

    public function testIndexWithAnotherNumberOfShardsIsReportedAsOutdatedAndLeftAlone(): void
    {
        $index = $this->createIndexWithShards(1);

        $result = $this->maintenance()->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame([$index], $this->aliasTargets());
        self::assertSame([$index], $this->aliasIndexes());
    }

    public function testCommandWarnsAboutAnIndexWithAnotherNumberOfShardsWithTheReindexInstructionAndSucceeds(): void
    {
        $index = $this->createIndexWithShards(1);
        $tester = $this->commandTester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString($index, $display);
        self::assertStringContainsString('catalog:reindex', $display);
        self::assertStringContainsString('WARNING', $display);
        self::assertSame([$index], $this->aliasTargets());
    }

    public function testIndexOfAnotherDefinitionWithAnotherNumberOfShardsIsReportedOnceAndLeftAlone(): void
    {
        $index = $this->createIndexWithShards(1);
        $this->markAsBuiltFromAnotherDefinition($index);

        $result = $this->maintenance()->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame([$index], $this->aliasTargets());
    }

    public function testDefinitionHashIgnoresShardsReplicasAndTheRefreshInterval(): void
    {
        self::assertSame(new ProductIndexDefinition(0)->hash(), new ProductIndexDefinition(2, '5s')->hash());
    }

    public function testSetupCreatesTheIndexWithTheRefreshIntervalOfTheDefinition(): void
    {
        $this->maintenance(definition: new ProductIndexDefinition(0, '5s'))->setup();

        self::assertSame('5s', $this->refreshInterval($this->aliasTargets()[0]));
    }

    public function testSetupSetsTheRefreshIntervalOfTheDefinitionOnAnExistingIndexWithoutRebuildingIt(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        self::assertSame('1s', $this->refreshInterval($index));
        self::esClient()->index(['index' => $this->alias(), 'id' => 'x', 'body' => $this->document('x'), 'refresh' => 'true']);

        $result = $this->maintenance(definition: new ProductIndexDefinition(0, '5s'))->setup();

        self::assertEquals(new SetupResult(), $result);
        self::assertSame([$index], $this->aliasTargets());
        self::assertSame([$index], $this->aliasIndexes());
        self::assertSame('5s', $this->refreshInterval($index));
        self::assertSame(1, $this->documentCount($index));

        $this->maintenance(definition: new ProductIndexDefinition(0, '500ms'))->setup();

        self::assertSame('500ms', $this->refreshInterval($index));
    }

    public function testSetupSetsTheRefreshIntervalOnAnIndexWithoutAnExplicitOneToo(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        self::esClient()->indices()->putSettings(['index' => $index, 'body' => ['index' => ['refresh_interval' => null]]]);
        self::assertNull($this->refreshInterval($index));

        $this->maintenance()->setup();

        self::assertSame('1s', $this->refreshInterval($index));
    }

    public function testSetupSetsTheRefreshIntervalOnAnIndexFromAnotherDefinitionToo(): void
    {
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        $this->markAsBuiltFromAnotherDefinition($index);

        $result = $this->maintenance(definition: new ProductIndexDefinition(0, '5s'))->setup();

        self::assertSame($index, $result->outdatedIndex);
        self::assertSame('5s', $this->refreshInterval($index));
    }

    public function testSetupLeavesTheIndexOfARebuildInProgressWithItsDisabledRefresh(): void
    {
        $this->maintenance()->setup();
        $rebuilt = $this->maintenance()->createIndex();

        $this->maintenance(definition: new ProductIndexDefinition(0, '5s'))->setup();

        self::assertSame('-1', $this->refreshInterval($rebuilt));
    }

    public function testSetupTakesTheRebuildAliasOffTheIndexOfARebuildThatEndedWithoutIt(): void
    {
        // A rebuild that crashed, or failed before the switch with both indexes kept, leaves the rebuild alias behind. setup
        // runs only under the lock, which no running rebuild lets it take, so the alias is an orphan: single writes must not
        // keep going into its index, which is never activated (here one of another document version).
        $this->maintenance()->setup();
        $left = $this->maintenance()->createIndex();
        IndexMeta::setDocumentVersion(self::esClient(), $left, ProductIndexDefinition::DOCUMENT_VERSION + 1);
        self::assertSame([$left], $this->rebuildAliasTargets());

        $result = $this->maintenance()->setup();

        self::assertSame([], $this->rebuildAliasTargets());
        self::assertTrue($this->indexExists($left), 'the index stays, reported as an orphan');
        self::assertSame([$left], $result->orphans);
    }

    public function testOrphanedIndexIsReportedNotDeleted(): void
    {
        $this->maintenance()->setup();
        $orphan = $this->maintenance()->createIndex();

        self::assertSame([$orphan], $this->maintenance()->setup()->orphans);

        self::assertTrue($this->indexExists($orphan));
        self::assertNotContains($orphan, $this->aliasTargets());
    }

    public function testRecreateDeletesTheAliasAndAllItsIndexesThenCreatesThemAgain(): void
    {
        $this->maintenance()->setup();
        [$previous] = $this->aliasTargets();
        $orphan = $this->maintenance()->createIndex();
        self::esClient()->index(['index' => $this->alias(), 'id' => 'x', 'body' => $this->document('x'), 'refresh' => 'true']);

        $this->maintenance()->recreate();

        $targets = $this->aliasTargets();
        self::assertCount(1, $targets);
        self::assertNotSame($previous, $targets[0]);
        self::assertSame($targets, $this->aliasIndexes(), 'The previous index and the orphan are gone.');
        self::assertFalse($this->indexExists($orphan));
        self::assertSame(0, $this->documentCount($targets[0]));
        self::assertSame($targets, $this->publishedAliasTargets(), 'The published alias points to the new index and to nothing else.');
    }

    public function testCommandCreatesTheIndexAndWarnsAboutOrphans(): void
    {
        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $orphan = $this->maintenance()->createIndex();

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertStringContainsString($orphan, $tester->getDisplay());
    }

    public function testCommandWarnsWithTheReindexInstructionAboutAnIndexFromAnotherDefinitionAndSucceeds(): void
    {
        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        [$index] = $this->aliasTargets();
        $this->markAsBuiltFromAnotherDefinition($index);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString($index, $display);
        self::assertStringContainsString('catalog:reindex', $display);
        self::assertStringContainsString('WARNING', $display);
        self::assertSame([$index], $this->aliasTargets());
        self::assertSame('another', $this->definitionHash($index));
    }

    public function testCommandReportsOrphansAndAnIndexFromAnotherDefinitionTogether(): void
    {
        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        [$index] = $this->aliasTargets();
        $this->markAsBuiltFromAnotherDefinition($index);
        $orphan = $this->maintenance()->createIndex();

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString($orphan, $display);
        self::assertStringContainsString('catalog:reindex', $display);
    }

    public function testCommandStaysSilentAboutTheDefinitionWhenItIsCurrent(): void
    {
        $tester = $this->commandTester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertStringNotContainsString('catalog:reindex', $tester->getDisplay());
    }

    public function testCommandStillFailsOnAPlainIndexAndOnTwoIndexesBehindTheAlias(): void
    {
        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $second = $this->maintenance()->createIndex();
        self::esClient()->indices()->putAlias(['index' => $second, 'name' => $this->alias()]);

        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertStringContainsString('2 indexes', $tester->getDisplay());
    }

    public function testCommandSucceedsWithoutChangesWhileARunWritesAnIndexOfThisVersionAndTheAliasIsOnOneIndex(): void
    {
        // The Job migrate of a compatible deployment runs setup while make reindex rebuilds the index: the index of the run
        // has the definition and the document version of this code and the alias is in place, so the deployment goes on
        // and the rebuild is left alone (no check of the definition of the active index either).
        $this->maintenance()->setup();
        [$index] = $this->aliasTargets();
        $this->markAsBuiltFromAnotherDefinition($index);
        $run = $this->startRun($index);
        $before = $this->aliasTargets();
        $indexes = $this->aliasIndexes();

        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        // The block of SymfonyStyle wraps long lines.
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString(\sprintf('The rebuild run %s writes the index "%s" of this version', $run['id'], $run['target']), $display);
        self::assertStringContainsString($index, $display);
        self::assertSame($before, $this->aliasTargets());
        self::assertSame($indexes, $this->aliasIndexes());
    }

    /**
     * @return iterable<string, array{\Closure(string): void}>
     */
    public static function incompatibleRunIndexes(): iterable
    {
        yield 'another document version' => [static fn (string $index) => IndexMeta::setDocumentVersion(self::esClient(), $index, ProductIndexDefinition::DOCUMENT_VERSION + 1)];
        yield 'another definition' => [static function (string $index): void {
            self::esClient()->indices()->putMapping(['index' => $index, 'body' => ['_meta' => ['definition_hash' => 'another']]]);
        }];
        yield 'no longer there' => [static function (string $index): void {
            self::esClient()->indices()->delete(['index' => $index]);
        }];
    }

    /**
     * @param \Closure(string): void $makeIncompatible
     */
    #[DataProvider('incompatibleRunIndexes')]
    public function testCommandRefusesAnIncompatibleDeploymentWhileARunWritesAnIndexItCannotConfirm(\Closure $makeIncompatible): void
    {
        // An incompatible deployment during a rebuild: the run writes an index of another definition or document version
        // (or one that is gone), which this version must neither fill nor activate. The Job migrate fails, so Argo CD
        // starts no pod of this version; the old version and its rebuild go on unchanged.
        $this->maintenance()->setup();
        $run = $this->startRun($this->aliasTargets()[0]);
        $makeIncompatible($run['target']);
        $before = $this->aliasTargets();
        $indexes = $this->aliasIndexes();
        $rebuild = $this->rebuildAliasTargets();

        $tester = $this->commandTester();
        self::assertSame(Command::FAILURE, $tester->execute([]));

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString(\sprintf('The rebuild run %s writes the index "%s"', $run['id'], $run['target']), $display);
        self::assertStringContainsString('catalog:reindex:abort', $display);
        self::assertSame($before, $this->aliasTargets());
        self::assertSame($indexes, $this->aliasIndexes());
        self::assertSame($rebuild, $this->rebuildAliasTargets());
    }

    public function testCommandRefusesWhileTheLockIsHeldWithoutARunEvenWithTheAliasOnOneIndex(): void
    {
        // The lock without an active run: a rebuild that is starting (before its run is saved, possibly before its index and
        // the rebuild alias exist), a synchronous rebuild, another setup or the creation of a product. Nothing tells which
        // index a rebuild will write, so a missing rebuild alias confirms nothing: the Job migrate fails and is retried.
        $this->maintenance()->setup();
        $before = $this->aliasTargets();
        $holder = $this->independentConnection();
        self::assertTrue($this->lock($holder)->tryAcquire());

        try {
            self::assertSame([], $this->rebuildAliasTargets());
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('rebuild or setup', $tester->getDisplay());

            // A rebuild alias on an index of this version confirms nothing either.
            $this->maintenance()->createIndex();
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertSame($before, $this->aliasTargets());
        } finally {
            $holder->close();
        }
    }

    public function testCommandStillFailsWhileARebuildRunsAndTheAliasIsMissingOrOnTwoIndexes(): void
    {
        $holder = $this->independentConnection();
        self::assertTrue($this->lock($holder)->tryAcquire());

        try {
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('rebuild or setup', $tester->getDisplay());

            // Both indexes get the alias.
            $this->createIndexWithShards(ProductIndexDefinition::SHARDS);
            $this->createIndexWithShards(ProductIndexDefinition::SHARDS);
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertStringContainsString('rebuild or setup', $tester->getDisplay());
        } finally {
            $holder->close();
        }
    }

    public function testRecreateIsStillRefusedWhileARebuildRuns(): void
    {
        $this->maintenance()->setup();
        $before = $this->aliasTargets();
        $holder = $this->independentConnection();
        self::assertTrue($this->lock($holder)->tryAcquire());

        try {
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute(['--recreate' => true]));
            self::assertStringContainsString('rebuild or setup', $tester->getDisplay());
            self::assertSame($before, $this->aliasTargets());
        } finally {
            $holder->close();
        }
    }

    public function testCommandFailsWithCodeOneAndTheInstruction(): void
    {
        self::esClient()->indices()->create(['index' => $this->alias()]);
        $tester = $this->commandTester();

        self::assertSame(Command::FAILURE, $tester->execute([]));

        self::assertStringContainsString('plain index', $tester->getDisplay());
    }

    public function testRecreateIsRefusedInProd(): void
    {
        $this->maintenance()->setup();
        $before = $this->aliasTargets();
        $tester = $this->commandTester('prod');

        self::assertSame(Command::FAILURE, $tester->execute(['--recreate' => true]));

        self::assertSame($before, $this->aliasTargets());
    }

    public function testCommandRecreates(): void
    {
        $this->maintenance()->setup();
        $before = $this->aliasTargets();

        self::assertSame(Command::SUCCESS, $this->commandTester()->execute(['--recreate' => true]));

        self::assertCount(1, $this->aliasTargets());
        self::assertNotSame($before, $this->aliasTargets());
    }

    public function testCommandRefusesWhileAnotherProcessHoldsTheRebuildLock(): void
    {
        $holder = $this->independentConnection();
        self::assertTrue($this->lock($holder)->tryAcquire());

        try {
            $tester = $this->commandTester();
            self::assertSame(Command::FAILURE, $tester->execute([]));
            self::assertSame([], $this->aliasIndexes());
        } finally {
            $holder->close();
        }
    }

    private function assertSetupFails(string $messagePart): void
    {
        try {
            $this->maintenance()->setup();
            self::fail('setup() did not fail.');
        } catch (SearchIndexError $e) {
            self::assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    /**
     * An index of the current definition with the given primary shards behind the alias: with another number than the
     * definition's, what an environment that built indexes of another number of shards left behind.
     */
    private function createIndexWithShards(int $shards): string
    {
        $body = new ProductIndexDefinition(0)->body();
        $body['settings']['number_of_shards'] = $shards;
        $index = $this->alias().'_20260101000000000_'.bin2hex(random_bytes(3));
        self::esClient()->indices()->create(['index' => $index, 'body' => $body + ['aliases' => [$this->alias() => new \stdClass()]]]);

        return $index;
    }

    private function markAsBuiltFromAnotherDefinition(string $index): void
    {
        self::esClient()->indices()->putMapping(['index' => $index, 'body' => ['_meta' => ['definition_hash' => 'another']]]);
    }

    private function commandTester(string $environment = 'test'): CommandTester
    {
        $application = new Application();
        $application->addCommand(new SetupSearchIndexCommand($this->maintenance(), $this->lock($this->connection()), $environment, $this->runs()));

        return new CommandTester($application->find('catalog:search-index:setup'));
    }

    /**
     * An active run of the asynchronous rebuild in the database (rolled back after the test) with a new index of this
     * version, as catalog:reindex --async leaves it while it takes batches.
     *
     * @return array{id: string, target: string}
     */
    private function startRun(string $previous): array
    {
        $target = $this->maintenance()->createIndex();
        $id = $this->runs()->start(AsyncProductSearchIndexRebuild::DOCUMENT_TYPE, $target, $previous, 100, new \DateTimeImmutable());

        return ['id' => $id, 'target' => $target];
    }

    private function runs(): SearchRebuildRuns
    {
        $runs = self::getContainer()->get(SearchRebuildRuns::class);
        self::assertInstanceOf(SearchRebuildRuns::class, $runs);

        return $runs;
    }

    private function lock(Connection $connection): PostgresSearchIndexRebuildLock
    {
        // The temporary alias keeps the lock apart from other tests and from test_products.
        return new PostgresSearchIndexRebuildLock($connection, $this->alias());
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function independentConnection(): Connection
    {
        // A plain DBAL configuration, so the DAMA static connection driver is not applied.
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->connection()->getParams();

        return DriverManager::getConnection($params, new DbalConfiguration());
    }

    private function definitionHash(string $index): mixed
    {
        $response = self::esClient()->indices()->getMapping(['index' => $index]);
        \assert($response instanceof Elasticsearch);

        $mapping = $response->asArray()[$index] ?? null;
        \assert(\is_array($mapping) && \is_array($mapping['mappings']) && \is_array($mapping['mappings']['_meta']));

        return $mapping['mappings']['_meta']['definition_hash'] ?? null;
    }

    private function refreshInterval(string $index): ?string
    {
        $response = self::esClient()->indices()->getSettings(['index' => $index]);
        \assert($response instanceof Elasticsearch);
        $settings = $response->asArray();
        \assert(\is_array($settings[$index]) && \is_array($settings[$index]['settings']) && \is_array($settings[$index]['settings']['index']));
        $value = $settings[$index]['settings']['index']['refresh_interval'] ?? null;
        \assert(null === $value || \is_string($value));

        return $value;
    }

    private function documentCount(string $index): int
    {
        self::esClient()->indices()->refresh(['index' => $index]);
        $response = self::esClient()->count(['index' => $index]);
        \assert($response instanceof Elasticsearch);
        $count = $response->asArray()['count'];
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $id): array
    {
        return [
            'id' => $id, 'version' => 1, 'name' => 'Name', 'public_id' => crc32($id), 'short_description' => '',
            'main_category_id' => 'c', 'category_ids' => ['c'], 'category_ancestor_ids' => ['c'], 'main_image' => null,
        ];
    }
}
