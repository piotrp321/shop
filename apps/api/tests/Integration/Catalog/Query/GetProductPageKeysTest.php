<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Query;

use App\Catalog\Application\Query\GetProductPageKeys;
use App\Catalog\Application\Query\ProductPageKeys;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Zenstruck\Foundry\Test\Factories;

/**
 * GetProductPageKeys on shop_test (rolled back after each test): the slug and the categories of a product with their
 * ancestors, drafts included.
 */
final class GetProductPageKeysTest extends KernelTestCase
{
    use Factories;

    public function testGivesTheSlugAndTheCategoriesWithTheirAncestorsOnceEach(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager);
        $sport = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        $categories->save($sport);
        $shoes = CategoryFactory::createOne(['name' => 'Obuwie', 'slug' => 'obuwie', 'parent' => $sport]);
        $categories->save($shoes);
        $road = CategoryFactory::createOne(['name' => 'Szosowe', 'slug' => 'szosowe', 'parent' => $shoes]);
        $categories->save($road);
        $other = CategoryFactory::createOne(['name' => 'Akcesoria', 'slug' => 'akcesoria']);
        $categories->save($other);
        $products = new DoctrineProductRepository($entityManager);
        $product = ProductFactory::createOne(['slug' => 'buty', 'mainCategory' => $road, 'additionalCategories' => [$shoes, $other]]);
        $products->save($product, null, null, new \DateTimeImmutable());
        $draft = ProductFactory::createOne(['slug' => 'szkic', 'status' => ProductStatus::Draft, 'mainCategory' => $other]);
        $products->save($draft, null, null, new \DateTimeImmutable());

        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $productId = $product->id()->toString();
        $draftId = $draft->id()->toString();
        $keys = $bus->dispatch(new GetProductPageKeys([strtoupper($productId), $draftId, '0192f0c4-7c1a-7c4e-9a6e-0000000000ff']))->last(HandledStamp::class)?->getResult();

        self::assertIsArray($keys);
        self::assertSame([$productId, $draftId], array_keys($keys));
        self::assertInstanceOf(ProductPageKeys::class, $keys[$productId]);
        self::assertInstanceOf(ProductPageKeys::class, $keys[$draftId]);
        self::assertSame('buty', $keys[$productId]->slug);
        $expected = array_map(static fn ($category): string => strtolower($category->id()->toString()), [$sport, $shoes, $road, $other]);
        $actual = $keys[$productId]->categoryIds;
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
        self::assertSame('szkic', $keys[$draftId]->slug);
        self::assertSame([strtolower($other->id()->toString())], $keys[$draftId]->categoryIds);
    }
}
