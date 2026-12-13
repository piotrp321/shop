<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Catalog;

use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\Application\Port\CategoryNotFound;
use App\Pricing\Application\Port\DescribedProduct;
use App\Pricing\Application\Port\DirectoryVariant;
use App\Pricing\Application\Port\InvalidPriceListCursor;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Infrastructure\Catalog\QueryBusProductDirectory;
use App\Shared\Domain\Exception\InvalidInput;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Pricing's directory of Catalog products, through the real query bus and shop_test.
 */
final class QueryBusProductDirectoryTest extends KernelTestCase
{
    use Factories;

    private QueryBusProductDirectory $directory;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $queryBus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queryBus);
        $this->directory = new QueryBusProductDirectory($queryBus);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
    }

    public function testSearchesTheCatalogProductsAsPagesOfPricingProducts(): void
    {
        $category = $this->saveCategory();
        $this->saveProduct($category, 'Zebra', TaxClassCode::Standard);
        $gel = $this->saveProduct($category, 'Alfa żel', TaxClassCode::EnergyGel);
        $this->saveProduct($category, 'Alfa baton', TaxClassCode::EnergyBar);

        $first = $this->directory->page('alfa', null, null, 1);
        $second = $this->directory->page('alfa', $category->id()->toString(), $first->next, 1);

        self::assertCount(1, $first->items);
        self::assertNotNull($first->next);
        self::assertSame([$gel->id()->toString()], array_map(static fn (ProductId $id): string => $id->toString(), $second->items));
        self::assertNull($second->next);
        $described = $this->directory->describeMany($second->items)[$gel->id()->toString()];
        self::assertSame(['Alfa żel', 'energy_gel'], [$described->product->name, $described->product->taxClass->toString()]);
    }

    public function testVariantsOfTheProductsWithTheirLabelsInPositionOrderKeyedByProduct(): void
    {
        $category = $this->saveCategory();
        $shoes = ProductFactory::createOne([
            'mainCategory' => $category,
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => [
                ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', 'values' => ['czarne', '41']],
                ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', 'values' => ['czarne', '40']],
            ],
        ]);
        new DoctrineProductRepository($this->entityManager)->save($shoes, null, null, new \DateTimeImmutable());
        $gel = $this->saveProduct($category, 'Żel', TaxClassCode::EnergyGel);
        $unknown = ProductId::fromString('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aff');

        $described = $this->directory->describeMany([ProductId::fromString($gel->id()->toString()), $unknown, ProductId::fromString($shoes->id()->toString())]);

        $summary = array_map(
            static fn (DescribedProduct $product): array => array_map(static fn (DirectoryVariant $variant): array => [$variant->id->toString(), $variant->label], $product->variants),
            $described,
        );
        $gelVariant = $gel->variants()->toList()[0]->id()->toString();
        self::assertNotSame($gel->id()->toString(), $gelVariant);
        self::assertSame(
            [
                $gel->id()->toString() => [[$gelVariant, '']],
                $shoes->id()->toString() => [['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b02', 'czarne, 41'], ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5b01', 'czarne, 40']],
            ],
            $summary,
        );
    }

    /**
     * The repricing after a change of class reads the class and the variants of one product, a draft too.
     */
    public function testTaxClassOfAProductWithItsVariantsDraftsIncluded(): void
    {
        $category = $this->saveCategory();
        $draft = ProductFactory::createOne([
            'mainCategory' => $category,
            'taxClass' => TaxClassCode::PrintedBook,
            'status' => ProductStatus::Draft,
            'variantAxes' => ['Okładka'],
            'variants' => [
                ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c02', 'values' => ['twarda']],
                ['id' => '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c01', 'values' => ['miękka']],
            ],
        ]);
        new DoctrineProductRepository($this->entityManager)->save($draft, null, null, new \DateTimeImmutable());

        $product = $this->directory->taxClassOf(ProductId::fromString($draft->id()->toString()));

        self::assertNotNull($product);
        self::assertSame($draft->id()->toString(), $product->productId->toString());
        self::assertSame('printed_book', $product->taxClass->toString());
        self::assertSame(
            ['0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c02', '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5c01'],
            array_map(static fn (VariantId $id): string => $id->toString(), $product->variantIds),
        );
    }

    public function testTaxClassOfAProductUnknownToCatalogIsNull(): void
    {
        self::assertNull($this->directory->taxClassOf(ProductId::fromString('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5aff')));
    }

    public function testAnUnknownCategoryIsACategoryNotFoundOfPricing(): void
    {
        $this->expectException(CategoryNotFound::class);

        $this->directory->page(null, '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60', null, 25);
    }

    public function testAMalformedCursorIsAnInvalidCursorOfPricing(): void
    {
        $this->expectException(InvalidPriceListCursor::class);

        $this->directory->page(null, null, 'garbage!', 25);
    }

    public function testOutOfRangeParametersAreRejectedAsInvalidInput(): void
    {
        try {
            $this->directory->page('a', null, null, 25);
            self::fail('Expected an InvalidInput exception.');
        } catch (\Throwable $failure) {
            self::assertInstanceOf(InvalidInput::class, $failure);
        }
    }

    private function saveCategory(): Category
    {
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);

        return $category;
    }

    private function saveProduct(Category $category, string $name, TaxClassCode $taxClass): Product
    {
        $product = ProductFactory::createOne(['mainCategory' => $category, 'name' => $name, 'taxClass' => $taxClass]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product;
    }
}
