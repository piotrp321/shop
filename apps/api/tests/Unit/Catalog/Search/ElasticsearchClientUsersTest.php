<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Tests\Support\Search\ElasticsearchReferences;
use PHPUnit\Framework\TestCase;

/**
 * Who may reach the Elasticsearch client (docs/features/admin-queries/spec.md, D13): a reader of the store reads only
 * through the published alias, so a new class that uses the client, its namespace, its factory or its services is a
 * decision made here, not by accident. The rule is {@see ElasticsearchReferences} (names resolved from the tokens of the
 * file, so an alias, a namespace import or the factory do not get around it). The readers that must see drafts stay
 * on the alias `products`.
 */
final class ElasticsearchClientUsersTest extends TestCase
{
    /**
     * @return array<string, string> the files that refer to the client, and why
     */
    private static function allowed(): array
    {
        return [
            'Catalog/Infrastructure/Search/ElasticsearchClientFactory.php' => 'creates the client',
            'Catalog/Infrastructure/Search/ElasticsearchBackofficeProductSource.php' => 'the product list of the panel and the snapshots of its exports: they must see the drafts (the alias products), and only through searches and points in time (docs/features/admin-queries/spec.md, D12; docs/features/csv-transfer/spec.md, E5)',
            'Catalog/Infrastructure/Search/ElasticsearchProductIndexStatus.php' => 'whether the search sees a write of the panel: the alias products (drafts too), a search by ids with the doc values of the version, never a read by id that sees a document before the refresh (D12)',
            'Catalog/Infrastructure/Search/ElasticsearchErrorClassifier.php' => 'the exceptions and the response of the client, no client',
            'Catalog/Infrastructure/Search/ElasticsearchProductSearch.php' => 'the searches of the store: the published alias only',
            'Catalog/Infrastructure/Search/ElasticsearchProductIndexer.php' => 'single writes and the count of the documents: the alias products (drafts too)',
            'Catalog/Infrastructure/Search/ElasticsearchSearchIndexMaintenance.php' => 'the indexes and the aliases themselves',
            'DemoData/Verify/SearchIndexVerifier.php' => 'the check of the index against the database of demo-data:verify (W13): reads by id (mget) of the alias products, drafts too, never a write and never the store',
            'Catalog/Infrastructure/Search/ElasticsearchSubtreeProductIds.php' => 'the reindexing of a subtree needs the drafts too: the alias products',
        ];
    }

    public function testOnlyTheListedFilesReachAnElasticsearchClient(): void
    {
        $root = \dirname(__DIR__, 4).'/src';
        $users = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' !== $file->getExtension()) {
                continue;
            }
            if ([] !== ElasticsearchReferences::in((string) file_get_contents($file->getPathname()))) {
                $users[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($users);

        $allowed = array_keys(self::allowed());
        sort($allowed);
        self::assertSame($allowed, $users, 'A file that reaches the Elasticsearch client was added or removed: a reader of the store must use the published alias (spec admin-queries, D13) and be listed here with the reason.');
    }
}
