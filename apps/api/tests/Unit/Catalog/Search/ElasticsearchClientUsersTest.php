<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use PHPUnit\Framework\TestCase;

/**
 * Who may hold an Elasticsearch client (docs/features/admin-queries/spec.md, D13): a reader of the store reads only
 * through the published alias, so a new class with a client is a decision made here, not by accident. The readers that
 * must see drafts stay on the alias `products`.
 */
final class ElasticsearchClientUsersTest extends TestCase
{
    /**
     * @return array<string, string> the classes that use the client, and why
     */
    private static function allowed(): array
    {
        return [
            'Catalog/Infrastructure/Search/ElasticsearchClientFactory.php' => 'creates the client',
            'Catalog/Infrastructure/Search/ElasticsearchBackofficeProductSource.php' => 'the product list of the panel: it must see the drafts (the alias products), and only through searches (docs/features/admin-queries/spec.md, D12)',
            'Catalog/Infrastructure/Search/ElasticsearchProductIndexStatus.php' => 'whether the search sees a write of the panel: the alias products (drafts too), a search by ids with the doc values of the version, never a read by id that sees a document before the refresh (D12)',
            'Catalog/Infrastructure/Search/ElasticsearchProductSearch.php' => 'the searches of the store: the published alias only',
            'Catalog/Infrastructure/Search/ElasticsearchProductIndexer.php' => 'single writes and the count of the documents: the alias products (drafts too)',
            'Catalog/Infrastructure/Search/ElasticsearchSearchIndexMaintenance.php' => 'the indexes and the aliases themselves',
            'Catalog/Infrastructure/Search/ElasticsearchSubtreeProductIds.php' => 'the reindexing of a subtree needs the drafts too: the alias products',
        ];
    }

    public function testOnlyTheListedClassesUseAnElasticsearchClient(): void
    {
        $root = \dirname(__DIR__, 4).'/src';
        $users = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' !== $file->getExtension()) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'Elastic\\Elasticsearch\\Client')) {
                $users[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($users);

        $allowed = array_keys(self::allowed());
        sort($allowed);
        self::assertSame($allowed, $users, 'A class that holds an Elasticsearch client was added or removed: a reader of the store must use the published alias (spec admin-queries, D13) and be listed here with the reason.');
    }
}
