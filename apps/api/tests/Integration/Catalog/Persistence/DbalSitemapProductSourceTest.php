<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalSitemapProductSource;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The products of the sitemap streamed from PostgreSQL: every status, in the order of `id`, lower case, with the time
 * of change; the transaction of the cursor is closed afterwards, also when the caller stops early.
 */
final class DbalSitemapProductSourceTest extends KernelTestCase
{
    use Factories;

    private DoctrineProductRepository $products;
    private Category $category;
    private DbalSitemapProductSource $source;
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->products = new DoctrineProductRepository($entityManager);
        $this->category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($this->category);
        $this->connection = $entityManager->getConnection();
        $this->source = new DbalSitemapProductSource($this->connection);
    }

    public function testStreamsEveryProductInTheOrderOfIdWithItsStatus(): void
    {
        $this->createProducts([3, 1, 2], [2]);
        $level = $this->connection->getTransactionNestingLevel();

        $products = iterator_to_array($this->source->products(), false);

        self::assertSame([self::id(1), self::id(2), self::id(3)], array_column($products, 'id'));
        self::assertSame(['Produkt 1', 'Produkt 2', 'Produkt 3'], array_column($products, 'name'));
        self::assertSame(
            array_map(fn (int $number): mixed => $this->connection->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [self::id($number)]), [1, 2, 3]),
            array_column($products, 'publicId'),
        );
        self::assertSame([true, false, true], array_column($products, 'published'));
        self::assertEqualsWithDelta(new \DateTimeImmutable(), $products[0]['updatedAt'], 60);
        self::assertSame($level, $this->connection->getTransactionNestingLevel());
    }

    public function testAnEmptyCatalogIsNothingAndStoppingEarlyClosesTheCursor(): void
    {
        self::assertSame([], iterator_to_array($this->source->products(), false));

        $this->createProducts([1, 2], []);
        $level = $this->connection->getTransactionNestingLevel();
        foreach ($this->source->products() as $product) {
            break;
        }

        self::assertSame($level, $this->connection->getTransactionNestingLevel());
        self::assertCount(2, iterator_to_array($this->source->products(), false));
    }

    /**
     * @param list<int> $numbers numbers of the products, in the order of creation
     * @param list<int> $drafts  numbers of the products that are drafts
     */
    private function createProducts(array $numbers, array $drafts): void
    {
        foreach ($numbers as $number) {
            $product = ProductFactory::createOne([
                'id' => self::id($number),
                'name' => 'Produkt '.$number,
                'mainCategory' => $this->category,
                'status' => \in_array($number, $drafts, true) ? ProductStatus::Draft : ProductStatus::Published,
            ]);
            $this->products->save($product, null, null, new \DateTimeImmutable());
        }
    }

    private static function id(int $number): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $number);
    }
}
