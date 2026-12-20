<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing;

use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Infrastructure\Catalog\QueryBusCatalogCategories;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\StatementCounter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The categories of variants from Catalog on the query bus (shop_test, rolled back after each test): read by the
 * products when the caller names the product of every variant, else by the variants, with the same answer.
 */
final class QueryBusCatalogCategoriesTest extends KernelTestCase
{
    use Factories;

    public function testTheProductsOfAllTheVariantsGiveTheSameCategoriesAsTheVariantsWithoutReadingThem(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $root = CategoryFactory::createOne();
        $categories->save($root);
        $child = CategoryFactory::createOne(['parent' => $root]);
        $categories->save($child);
        $other = CategoryFactory::createOne();
        $categories->save($other);
        [$first, $second] = [(string) Uuid::v4(), (string) Uuid::v4()];
        $sweater = ProductFactory::createOne(['mainCategory' => $other, 'additionalCategories' => [$child], 'variants' => [['id' => $first, 'values' => ['S']], ['id' => $second, 'values' => ['M']]], 'variantAxes' => ['Rozmiar']]);
        new DoctrineProductRepository($entityManager)->save($sweater, null, null, new \DateTimeImmutable());
        $unknownVariant = (string) Uuid::v4();
        $unknownProduct = (string) Uuid::v4();
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $adapter = new QueryBusCatalogCategories($bus);
        $counter = self::getContainer()->get(StatementCounter::class);
        self::assertInstanceOf(StatementCounter::class, $counter);
        $ids = array_map(VariantId::fromString(...), [$first, $second, $unknownVariant]);
        $product = $sweater->id()->toString();
        $expected = [
            $first => ['productId' => $product, 'categoryIds' => [$root->id()->toString(), $child->id()->toString(), $other->id()->toString()]],
            $second => ['productId' => $product, 'categoryIds' => [$root->id()->toString(), $child->id()->toString(), $other->id()->toString()]],
        ];

        $counter->record();
        $byVariants = $adapter->ofVariants($ids);
        $withIncompleteMap = $adapter->ofVariants($ids, [$first => ProductId::fromString($product)]);
        $fallback = $counter->recorded();
        $counter->record();
        $byProducts = $adapter->ofVariants($ids, [
            $first => ProductId::fromString(strtoupper($product)),
            $second => ProductId::fromString($product),
            $unknownVariant => ProductId::fromString($unknownProduct),
        ]);
        $byProductStatements = $counter->recorded();

        foreach ([$byVariants, $withIncompleteMap, $byProducts] as $answer) {
            self::assertEqualsCanonicalizing(array_keys($expected), array_keys($answer));
            foreach ($expected as $variantId => $variant) {
                self::assertSame($variant['productId'], $answer[$variantId]['productId']);
                self::assertEqualsCanonicalizing($variant['categoryIds'], $answer[$variantId]['categoryIds']);
            }
        }
        self::assertCount(2, $fallback, 'an incomplete map reads the variants');
        self::assertCount(1, $byProductStatements);
        self::assertStringNotContainsString('catalog_product_variant', $byProductStatements[0]);
    }
}
