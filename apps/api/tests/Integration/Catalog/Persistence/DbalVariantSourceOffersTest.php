<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalVariantSource;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The read of the offers (DbalVariantSource::ofProducts without the details) gives the same products, axes, tax classes,
 * statuses and variants in the same order as the read with them, for products of several variants, a draft and a product
 * with the default variant; it leaves the name and the image out. (That the covering indexes hold every column the read
 * takes is pinned by their definitions in ConcurrentIndexMigrationsTest; a plan cannot be pinned in a test, as the
 * visibility map of a table of a test is empty and the planner then picks an index by its size.).
 */
final class DbalVariantSourceOffersTest extends KernelTestCase
{
    private Connection $connection;

    /** @var list<ProductId> */
    private array $ids = [];

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->connection = $entityManager->getConnection();
        $category = $this->connection->fetchOne('SELECT gen_random_uuid()');
        self::assertIsString($category);
        $this->connection->executeStatement("INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES (?, 'Kategoria', ?, ?, NULL, 0, 1)", [$category, 'k'.substr($category, 0, 8), '/'.$category.'/']);
        // Three variants (in the reverse order of their ids, so that the position decides), one variant, a draft.
        foreach ([['published', 3], ['published', 1], ['draft', 2], ['published', 4]] as $n => [$status, $variants]) {
            $id = $this->connection->fetchOne('SELECT gen_random_uuid()');
            self::assertIsString($id);
            $this->ids[] = ProductId::fromString($id);
            $this->connection->executeStatement(
                'INSERT INTO catalog_product (id, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at)
                 VALUES (?, ?, \'\', ?, ?::jsonb, ?, 1, ?::jsonb, ?, now())',
                [$id, 'Produkt Żółć '.$n, 0 === $n % 2 ? 'standard' : 'reduced', '[{"key": "originals/'.$n.'.jpg", "alt": "Zdjęcie '.$n.'"}]', $category, '["Kolor"]', $status],
            );
            for ($position = 0; $position < $variants; ++$position) {
                $this->connection->executeStatement(
                    'INSERT INTO catalog_product_variant (id, product_id, position, option_values, values_key, sku) VALUES (gen_random_uuid(), ?, ?, ?::jsonb, ?, ?)',
                    [$id, $variants - $position, '["V'.$position.'"]', 'v'.$position, 'SKU-'.$n.'-'.$position],
                );
            }
        }
    }

    public function testTheOffersReadIsTheReadWithTheDetailsWithoutTheNameAndTheImage(): void
    {
        $source = new DbalVariantSource($this->connection);

        $full = array_column($source->ofProducts($this->ids), null, 'productId');
        $lean = array_column($source->ofProducts($this->ids, false), null, 'productId');

        self::assertCount(4, $full);
        self::assertSame([3, 1, 2, 4], array_map(static fn (ProductId $id): int => \count($full[$id->toString()]['variants']), $this->ids));
        // The variants are in the order of their positions: the last created has the first position.
        self::assertSame(['SKU-0-2', 'SKU-0-1', 'SKU-0-0'], array_column($full[$this->ids[0]->toString()]['variants'], 'sku'));
        self::assertNotNull($full[$this->ids[0]->toString()]['mainImage']);
        foreach ($full as $id => $row) {
            self::assertSame([...$row, 'name' => '', 'mainImage' => null], $lean[$id]);
        }
    }
}
