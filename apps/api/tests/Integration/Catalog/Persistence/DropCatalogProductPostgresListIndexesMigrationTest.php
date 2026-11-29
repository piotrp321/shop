<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Tests\Integration\Inventory\IndependentConnections;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\After;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration that drops the bigram and by-category indexes of the product list leaves the schema the statements of
 * the list read: the indexes of `main` stay, the index of the main category is back, and the function of the bigrams
 * is gone. The migration is not transactional (CONCURRENTLY), so it runs on a connection of its own, outside the DAMA
 * transaction; after each test the schema is put back to the state the migrations leave.
 */
final class DropCatalogProductPostgresListIndexesMigrationTest extends KernelTestCase
{
    use IndependentConnections;

    private const string MIGRATION = 'Version20261129130000DropCatalogProductPostgresListIndexes';
    private const array KEPT = [
        'catalog_product_name_id_idx',
        'catalog_product_updated_at_id_idx',
        'catalog_product_draft_name_id_idx',
        'catalog_product_draft_updated_at_id_idx',
        'catalog_product_without_images_idx',
        'catalog_product_name_trgm_idx',
        'catalog_product_primary_category_id_idx',
    ];
    private const array DROPPED = [
        'catalog_product_name_bigrams_idx',
        'catalog_product_category_name_id_idx',
        'catalog_product_category_updated_at_id_idx',
        'catalog_product_category_draft_name_id_idx',
        'catalog_product_category_draft_updated_at_id_idx',
        'catalog_product_category_without_images_name_id_idx',
        'catalog_product_category_without_images_updated_at_id_idx',
    ];

    private Connection $connection;
    private bool $wentDown = false;

    protected function setUp(): void
    {
        $this->connection = $this->independentConnection();
    }

    public function testTheListKeepsTheIndexesOfMainAndHasNoneOfTheOptimizations(): void
    {
        foreach (self::KEPT as $name) {
            self::assertTrue($this->validity($name), $name.' stays and is valid');
        }
        foreach (self::DROPPED as $name) {
            self::assertNull($this->validity($name), $name.' is dropped');
        }
        self::assertSame(0, $this->connection->fetchOne("SELECT count(*) FROM pg_proc WHERE proname = 'catalog_name_bigrams'"));
        self::assertStringEndsWith('USING btree (primary_category_id)', $this->definition('catalog_product_primary_category_id_idx'));
    }

    public function testTheMigrationIsNotTransactional(): void
    {
        self::assertFalse($this->migration()->isTransactional());
    }

    public function testDownBuildsTheDroppedIndexesAgainAndUpDropsThem(): void
    {
        $this->wentDown = true;
        $this->execute('down');

        foreach (self::DROPPED as $name) {
            self::assertTrue($this->validity($name), $name.' is built again');
        }
        self::assertNull($this->validity('catalog_product_primary_category_id_idx'));
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM pg_proc WHERE proname = 'catalog_name_bigrams'"));
        self::assertStringEndsWith('USING gin (catalog_name_bigrams((name)::text))', $this->definition('catalog_product_name_bigrams_idx'));

        $this->execute('up');
        $this->wentDown = false;

        foreach (self::DROPPED as $name) {
            self::assertNull($this->validity($name), $name.' is dropped again');
        }
        self::assertTrue($this->validity('catalog_product_primary_category_id_idx'));
        self::assertSame(0, $this->connection->fetchOne("SELECT count(*) FROM pg_proc WHERE proname = 'catalog_name_bigrams'"));
    }

    public function testARunOnTheSchemaItLeftChangesNothing(): void
    {
        $oid = $this->connection->fetchOne("SELECT oid FROM pg_class WHERE relname = 'catalog_product_primary_category_id_idx'");

        $this->execute('up');

        self::assertSame($oid, $this->connection->fetchOne("SELECT oid FROM pg_class WHERE relname = 'catalog_product_primary_category_id_idx'"));
        self::assertTrue($this->validity('catalog_product_primary_category_id_idx'));
    }

    /**
     * A test that failed between down and up must not leave the schema of the other tests changed.
     */
    #[After]
    protected function putTheSchemaBack(): void
    {
        if (!$this->wentDown) {
            return;
        }
        $this->wentDown = false;
        $connection = $this->independentConnection();
        $this->execute('up', $connection);
    }

    /**
     * @return bool|null whether the index is valid, null when there is none
     */
    private function validity(string $name): ?bool
    {
        $rows = $this->connection->fetchFirstColumn('SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?', [$name]);

        return [] === $rows ? null : (bool) $rows[0];
    }

    private function definition(string $name): string
    {
        $definition = $this->connection->fetchOne('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [$name]);
        self::assertIsString($definition);

        return $definition;
    }

    private function migration(?Connection $connection = null): AbstractMigration
    {
        $file = __DIR__.'/../../../../migrations/'.self::MIGRATION.'.php';
        self::assertFileExists($file);
        require_once $file;
        $class = 'DoctrineMigrations\\'.self::MIGRATION;
        self::assertTrue(class_exists($class), $class);
        $migration = new $class($connection ?? $this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }

    /**
     * As Doctrine Migrations runs a non-transactional migration: the direction plans the statements, each one then
     * commits on its own.
     */
    private function execute(string $direction, ?Connection $connection = null): void
    {
        $connection ??= $this->connection;
        $migration = $this->migration($connection);
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
