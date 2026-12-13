<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Query;

use App\Catalog\Application\Image\ImageFormat;
use App\Catalog\Application\Image\ImageSize;
use App\Catalog\Application\Port\ImageUrlGenerator;
use App\Catalog\Application\Query\BreadcrumbItem;
use App\Catalog\Application\Query\GetProductByPublicId;
use App\Catalog\Application\Query\ProductDetails;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Zenstruck\Foundry\Test\Factories;

/**
 * GetProductByPublicId on shop_test (rolled back after each test). Every variant id differs from the id of its product.
 */
final class GetProductByPublicIdTest extends KernelTestCase
{
    use Factories;

    private const string BLACK_42 = 'c0000000-0000-4000-8000-000000000001';
    private const string WHITE_43 = 'a0000000-0000-4000-8000-000000000002';
    private const string BLACK_43 = 'b0000000-0000-4000-8000-000000000003';

    private MessageBusInterface $queryBus;
    private EntityManagerInterface $entityManager;
    /** @var array{shoes: Category, road: Category, other: Category} */
    private array $categories;

    protected function setUp(): void
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $this->queryBus = $bus;
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $repository = new DoctrineCategoryRepository($this->entityManager, new SystemClock());
        $sport = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        $repository->save($sport);
        $shoes = CategoryFactory::createOne(['name' => 'Obuwie', 'slug' => 'obuwie', 'parent' => $sport]);
        $repository->save($shoes);
        $road = CategoryFactory::createOne(['name' => 'Szosowe', 'slug' => 'szosowe', 'parent' => $shoes]);
        $repository->save($road);
        $other = CategoryFactory::createOne(['name' => 'Akcesoria', 'slug' => 'akcesoria']);
        $repository->save($other);
        $this->categories = ['shoes' => $shoes, 'road' => $road, 'other' => $other];
    }

    public function testBreadcrumbRunsFromTheRootToTheMainCategory(): void
    {
        $product = $this->saveProduct(['mainCategory' => $this->categories['road'], 'additionalCategories' => [$this->categories['other']]]);

        $details = $this->details($product);

        self::assertSame(['Sport', 'Obuwie', 'Szosowe'], array_column($this->breadcrumb($details), 'name'));
        self::assertSame(
            [$this->categories['road']->id()->toString()],
            \array_slice(array_column($this->breadcrumb($details), 'id'), -1),
        );
        // Every element has the slug path of its category, from the root.
        self::assertSame(['sport', 'sport/obuwie', 'sport/obuwie/szosowe'], array_column($this->breadcrumb($details), 'path'));
    }

    public function testBreadcrumbOfARootCategoryIsThatCategory(): void
    {
        $product = $this->saveProduct(['mainCategory' => $this->categories['other']]);

        self::assertSame(['Akcesoria'], array_column($this->breadcrumb($this->details($product)), 'name'));
        self::assertSame(['akcesoria'], array_column($this->breadcrumb($this->details($product)), 'path'));
    }

    public function testProductFieldsAndImagesInThePositionOrderInTheProductSize(): void
    {
        $product = $this->saveProduct([
            'name' => 'Buty Puls',
            'shortDescription' => 'Lekkie buty.',
            'brand' => 'Puls',
            'description' => "Pierwszy akapit.\n\nDrugi akapit.",
            'parameters' => [['name' => 'Waga', 'value' => '250 g'], ['name' => 'Kolor', 'value' => 'czarny']],
            'mainCategory' => $this->categories['road'],
            'imageAlts' => ['Pierwsze', 'Drugie', 'Trzecie'],
        ]);

        $details = $this->details($product);

        self::assertSame($product->id()->toString(), $details->id);
        self::assertSame(['buty-puls', 'Buty Puls', 'Lekkie buty.'], [$details->slug, $details->name, $details->shortDescription]);
        self::assertSame(['Puls', "Pierwszy akapit.\n\nDrugi akapit."], [$details->brand, $details->description]);
        self::assertSame([['Waga', '250 g'], ['Kolor', 'czarny']], array_map(static fn ($parameter): array => [$parameter->name, $parameter->value], $details->parameters));
        self::assertSame(['Pierwsze', 'Drugie', 'Trzecie'], array_map(static fn ($image): string => $image->alt, $details->images));
        $urls = self::getContainer()->get(ImageUrlGenerator::class);
        self::assertInstanceOf(ImageUrlGenerator::class, $urls);
        foreach ($details->images as $position => $image) {
            self::assertSame('product', $image->size);
            self::assertSame('1:1', $image->aspectRatio);
            self::assertSame(['webp'], array_keys($image->variants));
            self::assertSame([640, 960, 1280, 1600], array_column($image->variants['webp'], 'width'));
            $key = $product->images()->toList()[$position]->key()->toString();
            self::assertSame(
                $urls->url($key, ImageSize::Product, 640, ImageFormat::Webp),
                $image->variants['webp'][0]['url'],
            );
        }
    }

    public function testProductWithoutImagesHasAnEmptyList(): void
    {
        $product = $this->saveProduct(['mainCategory' => $this->categories['other']]);

        self::assertSame([], $this->details($product)->images);
        self::assertSame([], $this->details($product)->zoomImages);
    }

    public function testZoomImagesAreTheSameImagesInTheZoomSize(): void
    {
        $product = $this->saveProduct([
            'mainCategory' => $this->categories['road'],
            'imageAlts' => ['Pierwsze', 'Drugie', 'Trzecie'],
        ]);

        $details = $this->details($product);

        self::assertSame(
            array_map(static fn ($image): string => $image->alt, $details->images),
            array_map(static fn ($image): string => $image->alt, $details->zoomImages),
        );
        $urls = self::getContainer()->get(ImageUrlGenerator::class);
        self::assertInstanceOf(ImageUrlGenerator::class, $urls);
        foreach ($details->zoomImages as $position => $image) {
            self::assertSame('zoom', $image->size);
            self::assertSame(['webp'], array_keys($image->variants));
            self::assertSame([1280, 1920, 2560], array_column($image->variants['webp'], 'width'));
            $key = $product->images()->toList()[$position]->key()->toString();
            self::assertSame($urls->url($key, ImageSize::Zoom, 2560, ImageFormat::Webp), $image->variants['webp'][2]['url']);
            self::assertStringContainsString('/rs:fit:2560:0/', $image->variants['webp'][2]['url']);
        }
    }

    public function testVariantsInThePositionOrderWithLabelsAndValuesInTheAxisOrder(): void
    {
        $product = $this->saveProduct([
            'mainCategory' => $this->categories['road'],
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => [
                ['id' => self::BLACK_42, 'values' => ['czarne', '42']],
                ['id' => self::WHITE_43, 'values' => ['Białe', '43']],
                ['id' => self::BLACK_43, 'values' => ['czarne', '43']],
            ],
        ]);

        $details = $this->details($product);

        self::assertSame(['Kolor', 'Rozmiar'], $details->variantAxes);
        self::assertSame(
            [
                [self::BLACK_42, 'czarne, 42', ['czarne', '42']],
                [self::WHITE_43, 'Białe, 43', ['Białe', '43']],
                [self::BLACK_43, 'czarne, 43', ['czarne', '43']],
            ],
            array_map(static fn ($variant): array => [$variant->variantId, $variant->label, $variant->values], $details->variants),
        );
    }

    public function testTheVariantsCarryTheirCodesAndTheGtinOnlyOfAGlobalTradeItemNumber(): void
    {
        $product = $this->saveProduct([
            'mainCategory' => $this->categories['road'],
            'variantAxes' => ['Rozmiar'],
            'variants' => [
                ['id' => self::BLACK_42, 'values' => ['42'], 'sku' => 'buty-42', 'ean' => '5901234123457'],
                ['id' => self::WHITE_43, 'values' => ['43'], 'sku' => 'buty-43', 'ean' => '2000000000008'],
                ['id' => self::BLACK_43, 'values' => ['44']],
            ],
        ]);

        $details = $this->details($product);

        self::assertSame(
            [['BUTY-42', '5901234123457', '5901234123457'], ['BUTY-43', '2000000000008', ''], ['', '', '']],
            array_map(static fn ($variant): array => [$variant->sku, $variant->ean, $variant->gtin], $details->variants),
        );
    }

    public function testProductWithoutAxesHasTheDefaultVariantWithAnEmptyLabel(): void
    {
        $product = $this->saveProduct(['mainCategory' => $this->categories['other'], 'variants' => [['id' => self::BLACK_42, 'values' => []]]]);

        $details = $this->details($product);

        self::assertSame([], $details->variantAxes);
        self::assertCount(1, $details->variants);
        self::assertSame([self::BLACK_42, '', []], [$details->variants[0]->variantId, $details->variants[0]->label, $details->variants[0]->values]);
    }

    public function testTheNumberIsTheOneTheDatabaseGaveAndTheSlugIsWorkedOutFromTheName(): void
    {
        $product = $this->saveProduct(['name' => 'Żółte Buty 2', 'mainCategory' => $this->categories['other']]);

        $details = $this->details($product);

        self::assertSame($this->number($product), $details->publicId);
        self::assertSame('zolte-buty-2', $details->slug);
    }

    public function testADraftGivesNullLikeAnUnknownNumber(): void
    {
        $draft = $this->saveProduct(['mainCategory' => $this->categories['road'], 'imageAlts' => ['Kurtka'], 'status' => ProductStatus::Draft]);

        self::assertNull($this->ask($this->number($draft)));
    }

    public function testAnUnknownNumberGivesNull(): void
    {
        $product = $this->saveProduct(['mainCategory' => $this->categories['road']]);

        self::assertNull($this->ask($this->number($product) + 1));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function saveProduct(array $attributes): Product
    {
        $product = ProductFactory::createOne($attributes);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product;
    }

    private function details(Product $product): ProductDetails
    {
        $details = $this->ask($this->number($product));
        self::assertInstanceOf(ProductDetails::class, $details);

        return $details;
    }

    /**
     * @return list<BreadcrumbItem>
     */
    private function breadcrumb(ProductDetails $details): array
    {
        return $details->breadcrumb;
    }

    private function number(Product $product): int
    {
        $number = $this->entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$product->id()->toString()]);
        self::assertIsInt($number);

        return $number;
    }

    private function ask(int $publicId): mixed
    {
        return $this->queryBus->dispatch(new GetProductByPublicId($publicId))->last(HandledStamp::class)?->getResult();
    }
}
