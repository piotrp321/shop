<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Backfill;

use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Infrastructure\Backfill\ProductCodesStep;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The backfill step of the codes of products (CSV-TRANSFER, K3): a product without a code gets the code of its id, the
 * same one the domain gives; a code given before is kept. On a temporary table that takes the place of catalog_product.
 */
final class ProductCodesStepTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $this->connection->executeStatement('CREATE TEMP TABLE catalog_product (LIKE public.catalog_product INCLUDING ALL)');
        $this->connection->executeStatement(
            "INSERT INTO catalog_product (id, slug, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at, code)
             SELECT gen_random_uuid(), 'p-'||n, 'P '||n, '', 'standard', '[]'::jsonb, gen_random_uuid(), 1, '[]'::jsonb, 'published', now(),
                    CASE WHEN n = 3 THEN 'WLASNY' END
             FROM generate_series(1, 7) n",
        );
    }

    public function testEveryProductWithoutACodeGetsTheCodeOfItsIdAcrossBatches(): void
    {
        $lines = [];

        new ProductCodesStep($this->connection, 2)->run(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $codes = $this->connection->fetchAllKeyValue("SELECT id, code FROM catalog_product WHERE slug <> 'p-3'");
        self::assertCount(6, $codes);
        foreach ($codes as $id => $code) {
            self::assertSame(ProductCode::ofId(ProductId::fromString((string) $id))->value(), $code);
        }
        self::assertSame('WLASNY', $this->connection->fetchOne("SELECT code FROM catalog_product WHERE slug = 'p-3'"));
        self::assertSame(['gave 6 product(s) the code of their id'], $lines);
    }

    public function testARunAgainChangesNothing(): void
    {
        $step = new ProductCodesStep($this->connection);
        $step->run(static function (): void {
        });
        $lines = [];

        $step->run(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['gave 0 product(s) the code of their id'], $lines);
        self::assertSame('catalog:product-codes', $step->name());
    }
}
