<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Demo;

use App\Catalog\Application\Port\CatalogReset;
use App\Catalog\Application\Port\ProductImageStorage;
use App\Catalog\Application\Search\ProductSearchIndexRebuilder;
use Doctrine\DBAL\Connection;

final readonly class DbalCatalogReset implements CatalogReset
{
    public function __construct(
        private Connection $connection,
        private ProductImageStorage $imageStorage,
        private ProductSearchIndexRebuilder $indexRebuilder,
    ) {
    }

    /**
     * Everything runs under the rebuild lock of the search index, which also refuses while an asynchronous rebuild run
     * is active: a refused reset changes nothing. The database goes first, so an event that is still in flight finds no
     * product to index. The runs of the reindexing of category subtrees go with their batches in the queue `jobs`; a
     * batch already taken by the worker finds no run and ends without effect. The published cut of the sitemap goes too: its boundaries are ids of
     * products that are gone (catalog:sitemap:cut publishes the next one). A failed step leaves the later ones undone;
     * running the reset again finishes the job. The originals go last, unless the caller keeps them.
     */
    public function reset(bool $keepOriginals = false): void
    {
        $this->indexRebuilder->reset(fn () => $this->connection->transactional(static function (Connection $connection): void {
            $connection->executeStatement('TRUNCATE catalog_product_category, catalog_product_variant, catalog_product, catalog_category_redirect, catalog_category, catalog_category_reindex, catalog_sitemap_cut');
            // The outbox (events not yet forwarded to the broker) and the batches of the reindexing runs.
            // `failed` stays for inspection, the queues of the other modules for their seeds.
            $connection->executeStatement("DELETE FROM messenger_messages WHERE queue_name IN ('outbox', 'jobs')");
            // The record of a full verification (demo-data:verify) is about data that is gone now.
            $connection->executeStatement('DELETE FROM demo_data_verification');
        }));
        if (!$keepOriginals) {
            $this->imageStorage->purge();
        }
    }
}
