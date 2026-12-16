<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Query;

use App\Catalog\Infrastructure\Persistence\Doctrine\DbalPromotedProducts;
use App\Tests\Integration\Pricing\Promotion\TestDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The published products of a list of variants (the section of the promotions) on PostgreSQL, in a transaction rolled
 * back after each test.
 */
final class DbalPromotedProductsTest extends TestCase
{
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c0001';

    private Connection $connection;
    private DbalPromotedProducts $products;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connect();
        $this->connection->beginTransaction();
        $this->connection->executeStatement(
            "INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES (?, 'Test', 'test-promoted', ?, NULL, 99, 1)",
            [self::CATEGORY, '/'.self::CATEGORY.'/'],
        );
        $this->products = new DbalPromotedProducts($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->connection->close();
        parent::tearDown();
    }

    public function testThePublishedProductsComeInTheOrderOfTheirFirstVariantOnceEach(): void
    {
        $this->insertProduct(1, 'published', true, [10, 11]);
        $this->insertProduct(2, 'published', false, [20]);
        $this->insertProduct(3, 'draft', true, [30]);
        $this->insertProduct(4, 'published', true, [40]);

        $products = $this->products->of([self::variant(40), self::variant(30), self::variant(11), self::variant(20), self::variant(10), self::variant(99)], 8);

        self::assertSame([self::productId(4), self::productId(1), self::productId(2)], array_map(static fn ($product): string => $product->id, $products));
        self::assertSame(['Produkt 4', 4, 'Opis 4', ['key' => 'originals/4.jpg', 'alt' => 'Zdjęcie 4']], [$products[0]->name, $products[0]->publicId, $products[0]->shortDescription, $products[0]->mainImage]);
        self::assertNull($products[2]->mainImage);
    }

    public function testTheLimitCutsTheListAndNothingGivesNothing(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->insertProduct($number, 'published', true, [$number * 10]);
        }

        self::assertCount(2, $this->products->of([self::variant(10), self::variant(20), self::variant(30)], 2));
        self::assertSame([], $this->products->of([], 8));
        self::assertSame([], $this->products->of([self::variant(99)], 8));
    }

    public function testAnIdThatIsNoUuidIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->products->of(['not-a-uuid'], 8);
    }

    /**
     * @param list<int> $variants
     */
    private function insertProduct(int $number, string $status, bool $withImage, array $variants): void
    {
        $this->connection->executeStatement(
            "INSERT INTO catalog_product (id, name, short_description, tax_class, images, primary_category_id, version, variant_axes, status, updated_at, public_id)
             OVERRIDING SYSTEM VALUE VALUES (?, ?, ?, 'standard', CAST(? AS jsonb), ?, 1, '[]'::jsonb, ?, now(), ?)",
            [self::productId($number), 'Produkt '.$number, 'Opis '.$number, $withImage ? '[{"key": "originals/'.$number.'.jpg", "alt": "Zdjęcie '.$number.'"}]' : '[]', self::CATEGORY, $status, $number],
        );
        foreach ($variants as $position => $variant) {
            $this->connection->executeStatement(
                "INSERT INTO catalog_product_variant (id, product_id, position, option_values) VALUES (?, ?, ?, '[]'::jsonb)",
                [self::variant($variant), self::productId($number), $position],
            );
        }
    }

    private static function productId(int $number): string
    {
        return \sprintf('0192f0c4-7c1a-7c4e-9a6e-7b7b00%06d', $number);
    }

    private static function variant(int $number): string
    {
        return \sprintf('0192f0c4-7c1a-7c4e-9a6e-5a5a00%06d', $number);
    }
}
