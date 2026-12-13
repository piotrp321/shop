<?php

declare(strict_types=1);

namespace App\Tests\Functional\Customer;

use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Customer\Domain\Wishlist;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The favourite products of the customer of the token (/api/v1/me/wishlist, docs/features/wishlist/spec.md) on
 * PostgreSQL (shop_test, rolled back after each test).
 */
final class WishlistEndpointTest extends WebTestCase
{
    use Factories;

    private const string PATH = '/api/v1/me/wishlist';
    private const string A = '0192f0c4-7c1a-7c4e-9a6e-00000000000a';
    private const string B = '0192f0c4-7c1a-7c4e-9a6e-00000000000b';
    private const string C = '0192f0c4-7c1a-7c4e-9a6e-00000000000c';
    private const string DRAFT = '0192f0c4-7c1a-7c4e-9a6e-00000000000d';
    private const string GONE = '0192f0c4-7c1a-7c4e-9a6e-00000000000e';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        // A, B and C are published, DRAFT is not, GONE does not exist: the merge takes only the first three.
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $category = CategoryFactory::createOne(['name' => 'Sport', 'slug' => 'sport']);
        new DoctrineCategoryRepository($entityManager, new SystemClock())->save($category);
        $products = new DoctrineProductRepository($entityManager);
        foreach ([[self::A, ProductStatus::Published], [self::B, ProductStatus::Published], [self::C, ProductStatus::Published], [self::DRAFT, ProductStatus::Draft]] as [$id, $status]) {
            $products->save(ProductFactory::createOne(['id' => $id, 'name' => 'Produkt '.substr($id, -1), 'mainCategory' => $category, 'status' => $status]), null, null, new \DateTimeImmutable());
        }
    }

    public function testAdditionAndRemovalAreIdempotentAndAnswerWithTheWholeList(): void
    {
        self::assertSame(['productIds' => []], $this->send('GET', self::PATH));
        self::assertSame('no-store, private', $this->client->getResponse()->headers->get('Cache-Control'));

        self::assertSame([self::A], $this->send('PUT', self::PATH.'/'.self::A)['productIds']);
        self::assertSame([self::A], $this->send('PUT', self::PATH.'/'.strtoupper(self::A))['productIds']);
        self::assertResponseStatusCodeSame(200);
        $this->send('PUT', self::PATH.'/'.self::B);
        self::assertSame([self::B, self::A], $this->send('PUT', self::PATH.'/'.self::A)['productIds']);

        self::assertSame([self::B], $this->send('DELETE', self::PATH.'/'.self::A)['productIds']);
        self::assertSame([self::B], $this->send('DELETE', self::PATH.'/'.self::A)['productIds']);
        self::assertResponseStatusCodeSame(200);
    }

    public function testAMergeJoinsTheGuestListBehindTheAccountWithoutRepeats(): void
    {
        $this->send('PUT', self::PATH.'/'.self::A);

        $merged = $this->send('POST', self::PATH.'/merge', ['productIds' => [self::A, self::B, strtoupper(self::B), self::C]]);

        self::assertResponseStatusCodeSame(200);
        self::assertEqualsCanonicalizing([self::A, self::B, self::C], $merged['productIds']);
        // The answer is the list as a later read gives it.
        self::assertSame($merged['productIds'], $this->send('GET', self::PATH)['productIds']);
        self::assertEquals(3, $this->connection->fetchOne('SELECT count(*) FROM customer_wishlist_item'));
    }

    public function testAMergeLeavesOutProductsThatAreGoneOrHidden(): void
    {
        $merged = $this->send('POST', self::PATH.'/merge', ['productIds' => [self::GONE, self::DRAFT, self::A]]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([self::A], $merged['productIds']);
        self::assertEquals(1, $this->connection->fetchOne('SELECT count(*) FROM customer_wishlist_item'));
    }

    public function testTheListOfAnotherCustomerIsNeverSeenOrChanged(): void
    {
        $this->send('PUT', self::PATH.'/'.self::A);
        $other = TestTokenFactory::customer(['sub' => 'kc-other-customer']);

        self::assertSame(['productIds' => []], $this->request('GET', self::PATH, null, $other));
        $this->request('DELETE', self::PATH.'/'.self::A, null, $other);

        self::assertSame(['productIds' => [self::A]], $this->send('GET', self::PATH));
    }

    public function testTheLimitIs409ForAnAdditionAndATrimmedListForAMerge(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO customer_wishlist_item (customer_id, product_id, created_at, checked_at) SELECT 'kc-full-customer', gen_random_uuid(), now(), now() FROM generate_series(1, ?)",
            [Wishlist::LIMIT],
        );
        $token = TestTokenFactory::customer(['sub' => 'kc-full-customer']);

        $problem = $this->request('PUT', self::PATH.'/'.self::A, null, $token);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('tag:piotrp321.github.io,2026:shop/problems/wishlist-limit-reached', $problem['type']);

        $merged = $this->request('POST', self::PATH.'/merge', ['productIds' => [self::A]], $token);
        self::assertResponseStatusCodeSame(200);
        $ids = $merged['productIds'];
        self::assertIsArray($ids);
        self::assertCount(Wishlist::LIMIT, $ids);
        self::assertNotContains(self::A, $ids);
    }

    public function testABadMergeBodyIs4xxNeverAServerError(): void
    {
        foreach ([['productIds' => 'x'], ['productIds' => ['nope']], ['productIds' => [1]], ['productIds' => ['']], ['productIds' => [null]], ['productIds' => [[self::A]]], ['productIds' => ['a' => self::A]], ['productIds' => array_fill(0, Wishlist::LIMIT + 1, self::A)], new \stdClass()] as $body) {
            $this->send('POST', self::PATH.'/merge', $body);
            self::assertResponseStatusCodeSame(422, json_encode($body, \JSON_THROW_ON_ERROR));
        }
        $this->send('PUT', self::PATH.'/not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testATokenIsRequired(): void
    {
        foreach ([['GET', self::PATH], ['PUT', self::PATH.'/'.self::A], ['DELETE', self::PATH.'/'.self::A], ['POST', self::PATH.'/merge']] as [$method, $path]) {
            $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertResponseStatusCodeSame(401, $method);
        }
    }

    /**
     * @param array<mixed>|object|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, array|object|null $body = null): array
    {
        return $this->request($method, $path, $body, TestTokenFactory::customer());
    }

    /**
     * @param array<mixed>|object|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array|object|null $body, string $token): array
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: null === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : [];
    }
}
