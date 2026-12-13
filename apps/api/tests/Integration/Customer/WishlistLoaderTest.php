<?php

declare(strict_types=1);

namespace App\Tests\Integration\Customer;

use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\DemoData\Orders\WishlistLoader;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The generator step of the favourites after the catalog was regenerated (docs/features/wishlist/spec.md, D9): the
 * favourites of products that are gone are removed, the others stay.
 */
final class WishlistLoaderTest extends KernelTestCase
{
    use Factories;

    private const string KEPT = '0192f0c4-7c1a-7c4e-9a6e-000000000031';
    private const string GONE = '0192f0c4-7c1a-7c4e-9a6e-000000000032';

    public function testFavouritesOfProductsThatAreGoneAreRemovedAndTheOthersStay(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        new DoctrineProductRepository($entityManager)->save(ProductFactory::createOne(['id' => self::KEPT, 'name' => 'Buty', 'mainCategory' => $category]), null, null, new \DateTimeImmutable());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        foreach ([self::KEPT, self::GONE] as $product) {
            $connection->executeStatement('INSERT INTO customer_wishlist_item (customer_id, product_id, created_at, checked_at) VALUES (?, ?, now(), now())', ['kc-customer', $product]);
        }

        $loader = self::getContainer()->get(WishlistLoader::class);
        self::assertInstanceOf(WishlistLoader::class, $loader);
        $loader->load();

        self::assertSame([self::KEPT], $connection->fetchFirstColumn('SELECT product_id FROM customer_wishlist_item'));
    }
}
