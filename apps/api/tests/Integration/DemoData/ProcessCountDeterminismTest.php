<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoData;

use App\DemoData\Copy\Sql;
use App\Inventory\Domain\Warehouse\Warehouse;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The rows of the catalog, price, order and stock steps do not depend on the number of processes: bin/console processes
 * (APP_ENV=test) write the parts of the products, the prices and the orders with 1, 3 and 4 workers, and the checksum of
 * every table (without the random guest tokens and idempotency keys) is the same. The processes commit,
 * so the test reads and cleans the tables through a connection of its own, outside the transaction of the test; it
 * empties the tables before and after every run. Its own group, so a run that cannot start processes can leave it out.
 */
#[Group('demo-data-processes')]
final class ProcessCountDeterminismTest extends KernelTestCase
{
    private const string ANCHOR = '2026-11-17T00:00:00Z';
    /** The tables and the columns their rows are ordered by in the checksum. */
    private const array TABLES = [
        'catalog_category' => 't.id',
        'catalog_product' => 't.id',
        'catalog_product_variant' => 't.id',
        'catalog_product_category' => 't.product_id, t.category_id',
        'pricing_variant_price' => 't.variant_id',
        'pricing_price_history' => 't.id',
        'pricing_promotion' => 't.id',
        'pricing_promotion_variant' => 't.promotion_id, t.variant_id',
        'pricing_discount_code' => 't.id',
        'ordering_order' => 't.id',
        'ordering_order_line' => 't.id',
        'ordering_order_status_change' => 't.order_id, t.position',
        'payment_payment' => 't.id',
        'pricing_discount_code_usage' => 't.id',
        'inventory_stock_item' => 't.variant_id',
        'inventory_reservation' => 't.reservation_key',
        'inventory_reservation_line' => 't.reservation_key, t.variant_id',
        'inventory_stock_movement' => 't.id',
        'inventory_warehouse' => 't.id',
        'inventory_warehouse_stock' => 't.variant_id, t.warehouse_id',
        'inventory_stock_transfer' => 't.id',
        'inventory_stock_transfer_line' => 't.transfer_id, t.variant_id',
        'invoicing_invoice' => 't.id',
        'review_product_review' => 't.id',
        'review_product_rating' => 't.product_id',
    ];
    /** The columns left out of the checksum: the guest tokens, the idempotency keys and the public id of a product (the next number of the identity). */
    private const array RANDOM_COLUMNS = [
        'catalog_product' => ['public_id'],
        'ordering_order' => ['access_token', 'idempotency_key'],
        'payment_payment' => ['idempotency_key'],
    ];

    private Connection $control;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
        $this->empty();
    }

    protected function tearDown(): void
    {
        $this->empty();
        $this->control->close();
        parent::tearDown();
    }

    public function testTheCatalogPriceOrderStockAndInvoiceRowsAreTheSameWithOneThreeAndFourProcesses(): void
    {
        $sums = [];
        foreach ([1, 3, 4] as $processes) {
            $this->generate($processes);
            $sums[$processes] = $this->checksums();
            self::assertSame(2_000, Sql::int($this->control->fetchOne('SELECT count(*) FROM catalog_product')), $processes.' processes');
            // The checksum below would be the same for empty columns, so the new fields must be there.
            self::assertSame(0, Sql::int($this->control->fetchOne("SELECT count(*) FROM catalog_product WHERE brand = '' OR description = '' OR parameters = '[]'::jsonb")), $processes.' processes: a product without the content fields');
            self::assertSame(0, Sql::int($this->control->fetchOne('SELECT count(*) FROM catalog_product_variant WHERE sku IS NULL OR ean IS NULL')), $processes.' processes: a variant without the codes');
            self::assertGreaterThan(5_000, Sql::int($this->control->fetchOne('SELECT count(*) FROM pricing_variant_price')), $processes.' processes');
            self::assertSame(5_000, Sql::int($this->control->fetchOne('SELECT count(*) FROM ordering_order')), $processes.' processes');
            $this->empty();
        }

        self::assertNotContains('empty', $sums[1]);
        self::assertSame(array_keys(self::TABLES), array_keys($sums[1]));
        self::assertSame($sums[1], $sums[3]);
        self::assertSame($sums[1], $sums[4]);
    }

    private function generate(int $processes): void
    {
        $this->runConsole(['demo-data:categories']);

        $running = [];
        for ($worker = 0; $worker < $processes; ++$worker) {
            $running[$worker] = $this->start(['demo-data:products', '--worker='.$worker, '--workers='.$processes]);
        }
        $this->await($running, $processes, 'products');

        $this->runConsole(['demo-data:promotions']);

        $running = [];
        for ($worker = 0; $worker < $processes; ++$worker) {
            $running[$worker] = $this->start(['demo-data:orders', '--worker='.$worker, '--workers='.$processes]);
        }
        $this->await($running, $processes, 'orders');
        $this->runConsole(['demo-data:stock']);
        $this->runConsole(['demo-data:invoices']);
        $this->runConsole(['demo-data:reviews']);
        $this->runConsole(['demo-data:order-numbers']);
    }

    /**
     * @param array<int, array{resource, array<int, resource>}> $running
     */
    private function await(array $running, int $processes, string $step): void
    {
        foreach ($running as $worker => [$process, $pipes]) {
            $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
            $code = proc_close($process);
            self::assertSame(0, $code, \sprintf('%s, worker %d of %d: %s', $step, $worker, $processes, $output));
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function runConsole(array $arguments): void
    {
        [$process, $pipes] = $this->start($arguments);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $output);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{resource, array<int, resource>}
     */
    private function start(array $arguments): array
    {
        $command = [\PHP_BINARY, \dirname(__DIR__, 3).'/bin/console', ...$arguments, '--demo-profile=small', ...(str_starts_with($arguments[0], 'demo-data:products') ? ['--local-photos'] : []), '--anchor='.self::ANCHOR, '--env=test', '--no-interaction'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    private function empty(): void
    {
        $this->control->executeStatement('TRUNCATE catalog_product_category, catalog_product_variant, catalog_product, catalog_category_redirect, catalog_category, pricing_variant_price, pricing_price_history, pricing_promotion_variant, pricing_promotion, pricing_discount_code_usage, pricing_discount_code,
            ordering_unpaid_order_claim, ordering_order_notification, ordering_return_request_notification, ordering_order_return_notification, ordering_order_access_link_notification, ordering_return_request, ordering_order_return, ordering_order_note, ordering_order_status_change, ordering_order_details_change, ordering_order_line, ordering_order_delivery_vat, ordering_order, payment_payment, inventory_stock_transfer_line, inventory_stock_transfer, inventory_reservation_line, inventory_reservation, inventory_stock_movement, inventory_warehouse_stock, inventory_stock_item, invoicing_invoice_notification, invoicing_invoice, review_product_review, review_product_rating RESTART IDENTITY');
        // The processes commit the warehouses of the generator; the main one belongs to the migration and stays.
        $this->control->executeStatement('DELETE FROM inventory_warehouse WHERE id <> ?', [Warehouse::MAIN_ID]);
    }

    /**
     * @return array<string, string>
     */
    private function checksums(): array
    {
        $sums = [];
        foreach (self::TABLES as $table => $order) {
            $row = isset(self::RANDOM_COLUMNS[$table]) ? '(to_jsonb(t) - '.implode(' - ', array_map(static fn (string $column): string => "'".$column."'", self::RANDOM_COLUMNS[$table])).')::text' : 't::text';
            $sums[$table] = Sql::string($this->control->fetchOne(\sprintf("SELECT coalesce(md5(string_agg(%s, '|' ORDER BY %s)), 'empty') FROM %s t", $row, $order, $table)));
        }

        return $sums;
    }
}
