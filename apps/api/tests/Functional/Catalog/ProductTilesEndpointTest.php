<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/product-tiles on PostgreSQL (shop_test, rolled back after each test).
 */
final class ProductTilesEndpointTest extends WebTestCase
{
    use Factories;

    private const string FIRST = '0192f0c4-7c1a-7c4e-9a6e-000000000021';
    private const string SECOND = '0192f0c4-7c1a-7c4e-9a6e-000000000022';
    private const string DRAFT = '0192f0c4-7c1a-7c4e-9a6e-000000000023';
    private const string UNKNOWN = '0192f0c4-7c1a-7c4e-9a6e-000000000099';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $products = new DoctrineProductRepository($entityManager);
        foreach ([[self::FIRST, 'Buty szosowe Asfalt', ProductStatus::Published], [self::SECOND, 'Kurtka', ProductStatus::Published], [self::DRAFT, 'Szkic', ProductStatus::Draft]] as [$id, $name, $status]) {
            $products->save(ProductFactory::createOne(['id' => $id, 'name' => $name, 'mainCategory' => $category, 'imageAlts' => [$name], 'status' => $status]), null, null, new \DateTimeImmutable());
        }
    }

    public function testTilesComeInTheOrderSentWithoutDraftsAndUnknownProducts(): void
    {
        $body = $this->get([self::SECOND, self::DRAFT, self::UNKNOWN, strtoupper(self::FIRST), self::SECOND]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([self::SECOND, self::FIRST], array_column($body['items'], 'id'));
        self::assertSame(['id', 'publicId', 'name', 'slug', 'shortDescription', 'image', 'rating'], array_keys($body['items'][1]));
        self::assertSame('buty-szosowe-asfalt', $body['items'][1]['slug']);
        self::assertNotNull($body['items'][1]['image']);
    }

    public function testABadQueryIs400(): void
    {
        foreach ([[], ['nope'], array_fill(0, 49, self::FIRST)] as $ids) {
            $this->get($ids);
            self::assertResponseStatusCodeSame(400);
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return array{items: list<array<string, mixed>>}
     */
    private function get(array $ids): array
    {
        $query = implode('&', array_map(static fn (string $id): string => 'productId='.$id, $ids));
        $this->client->request('GET', '/api/v1/product-tiles'.('' === $query ? '' : '?'.$query));
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        /** @var array{items: list<array<string, mixed>>} $decoded */

        return $decoded;
    }
}
