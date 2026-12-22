<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\PriceHistoryRecordFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Integration\Inventory\StockFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/product-views/{publicId} on PostgreSQL (shop_test, rolled back after each test): the page of a product
 * in one answer, equal to the three reads it replaces and as fresh as they are (the same tags).
 */
final class ProductViewEndpointTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private string $productId;
    private int $publicId;
    /** @var list<string> the variants in the order of their prices, the cheapest first */
    private array $variantIds;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $variants = [
            ['id' => (string) Uuid::v4(), 'values' => ['czarne', '42']],
            ['id' => (string) Uuid::v4(), 'values' => ['białe', '43']],
        ];
        $product = ProductFactory::createOne([
            'mainCategory' => $category,
            'imageAlts' => ['Pierwsze'],
            'variantAxes' => ['Kolor', 'Rozmiar'],
            'variants' => $variants,
        ]);
        new DoctrineProductRepository($entityManager)->save($product, null, null, new \DateTimeImmutable());
        foreach ($variants as $index => $variant) {
            VariantPriceRecordFactory::store($entityManager, ['variantId' => $variant['id'], 'gross' => 30_000 + $index * 1_000, 'taxClass' => 'standard', 'vatRateBp' => 2300]);
            StockFixture::stock($entityManager->getConnection(), 20, variantId: $variant['id']);
        }
        $this->productId = $product->id()->toString();
        $this->variantIds = array_column($variants, 'id');
        $number = $entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$this->productId]);
        self::assertIsInt($number);
        $this->publicId = $number;
    }

    public function testTheBodyIsTheBodiesOfTheThreeReadsItReplaces(): void
    {
        $view = $this->get('/api/v1/product-views/'.$this->publicId);
        $viewHeaders = $this->client->getResponse()->headers;

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['details', 'offer', 'reviews'], array_keys($view));

        $details = $this->get('/api/v1/products/'.$this->publicId);
        $detailsHeaders = $this->client->getResponse()->headers;
        $offers = $this->get('/api/v1/product-offers?productId='.$this->productId);
        $offersHeaders = $this->client->getResponse()->headers;
        $reviews = $this->get('/api/v1/products/'.$this->productId.'/reviews');
        $reviewsHeaders = $this->client->getResponse()->headers;

        self::assertSame($details, $view['details']);
        self::assertIsArray($offers['items']);
        self::assertSame($offers['items'][0], $view['offer']);
        self::assertSame($reviews, $view['reviews']);
        self::assertIsArray($view['offer']);
        self::assertSame(30_000, $view['offer']['fromGross']);

        // The answer is purged by every tag that purges one of the three reads (the price, the stock and the ratings
        // purge the tag of the product, a new publication the tag of the page), so it is as fresh as they are.
        $tags = static fn (ResponseHeaderBag $headers): array => explode(' ', (string) $headers->get('xkey'));
        $union = array_unique([...$tags($detailsHeaders), ...$tags($offersHeaders), ...$tags($reviewsHeaders)]);
        self::assertEqualsCanonicalizing($union, $tags($viewHeaders));
        self::assertSame(['catalog', 'product-'.$this->productId], $tags($viewHeaders));
        self::assertTrue($viewHeaders->hasCacheControlDirective('public'));
        self::assertSame('60', $viewHeaders->getCacheControlDirective('max-age'));
        self::assertSame('3600', $viewHeaders->getCacheControlDirective('s-maxage'));
    }

    public function testAPromotionAndAPublishedReviewAreCarriedLikeTheirOwnEndpointsCarryThem(): void
    {
        $connection = $this->entityManager->getConnection();
        $first = $this->variantIds[0];
        $now = new \DateTimeImmutable('@'.time());
        PriceHistoryRecordFactory::store($this->entityManager, ['variantId' => $first, 'changedAt' => $now->modify('-40 days'), 'grossAmount' => 30_000]);
        $promotionId = (string) Uuid::v7();
        $connection->executeStatement(
            'INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, ?, \'catalog\', \'percent\', 20, false, true, true, true, ?, ?, NOW(), NOW(), 1)',
            [$promotionId, 'Promocja', $now->modify('-1 day')->format(\DATE_ATOM), $now->modify('+5 days')->format(\DATE_ATOM)],
        );
        $connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$promotionId, $first]);
        $connection->executeStatement(
            "INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, body, status, submitted_at, moderated_at, moderated_by, version) VALUES (?, ?, 'customer-1', 'Anna N.', 5, 'Dobre.', 'approved', now(), now(), 'kc-staff-1', 2)",
            [(string) Uuid::v7(), $this->productId],
        );
        $connection->executeStatement('INSERT INTO review_product_rating (product_id, stars_5) VALUES (?, 1)', [$this->productId]);

        $view = $this->get('/api/v1/product-views/'.$this->publicId);
        $offers = $this->get('/api/v1/product-offers?productId='.$this->productId);
        $reviews = $this->get('/api/v1/products/'.$this->productId.'/reviews');

        self::assertIsArray($offers['items']);
        self::assertSame($offers['items'][0], $view['offer']);
        self::assertSame($reviews, $view['reviews']);
        self::assertIsArray($view['offer']);
        self::assertIsArray($view['offer']['fromPromotion']);
        self::assertIsArray($reviews['items']);
        self::assertCount(1, $reviews['items']);
    }

    public function testAnUnknownNumberAndADraftAreNotFoundWithTheTagOfThePage(): void
    {
        $problem = $this->get('/api/v1/product-views/9007199254740991');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Produkt nie istnieje.', $problem['detail']);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('60', $headers->getCacheControlDirective('max-age'));
        self::assertFalse($headers->hasCacheControlDirective('s-maxage'));
        self::assertSame('catalog product-page-9007199254740991', $headers->get('xkey'));

        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);
        $draft = ProductFactory::createOne(['mainCategory' => $category, 'status' => ProductStatus::Draft]);
        new DoctrineProductRepository($this->entityManager)->save($draft, null, null, new \DateTimeImmutable());
        $number = $this->entityManager->getConnection()->fetchOne('SELECT public_id FROM catalog_product WHERE id = ?', [$draft->id()->toString()]);
        self::assertIsInt($number);
        $this->get('/api/v1/product-views/'.$number);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('catalog product-page-'.$number, $this->client->getResponse()->headers->get('xkey'));
    }

    public function testAnAddressThatIsNoNumberIsNoRoute(): void
    {
        $this->client->request('GET', '/api/v1/product-views/buty');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('public'));

        $this->client->request('POST', '/api/v1/product-views/'.$this->publicId);
        self::assertResponseStatusCodeSame(405);
    }

    /**
     * @return array<mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
