<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The autovacuum of inventory_stock_item and pricing_variant_price after 0.1% of their rows are dead (about 30 000 of
 * 30 million) instead of the default 20% (6 million), docs/features/runtime-config/spec.md, "Postgres". Every update of a
 * stock level is non-HOT (the partial indexes by physical - reserved), and so is every update of a price (the covering
 * index of the read holds the columns that change): only a vacuum removes the dead versions and sets the pages back in
 * the visibility map, and until then the index-only scans of the offers read the heap.
 *
 * vacuum_index_cleanup = on: with the default (auto) a vacuum skips the cleaning of the indexes when under 2% of the pages
 * hold dead items, and the pages that hold them then stay out of the visibility map, which is what the setting is meant
 * to bring back. The cleaning reads every index of the table once per run, so the threshold bounds how often that happens.
 * The cost delay of 10 ms (the default is 2 ms) keeps a run from taking the disk of the measurements: at most about 80 MB/s.
 *
 * Only the storage parameters change: no rewrite, a short SHARE UPDATE EXCLUSIVE lock.
 */
final class Version20261221100000TuneStockAndPriceAutovacuum extends AbstractMigration
{
    private const array TABLES = ['inventory_stock_item', 'pricing_variant_price'];

    public function getDescription(): string
    {
        return 'inventory_stock_item, pricing_variant_price: autovacuum after 0.1% dead rows, with the cleaning of the indexes.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s SET (autovacuum_vacuum_scale_factor = 0.001, vacuum_index_cleanup = on, autovacuum_vacuum_cost_delay = 10)', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s RESET (autovacuum_vacuum_scale_factor, vacuum_index_cleanup, autovacuum_vacuum_cost_delay)', $table));
        }
    }
}
