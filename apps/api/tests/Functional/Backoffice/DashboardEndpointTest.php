<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Catalog\Application\Port\ProductTableStatistics;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresProductTableStatistics;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;

/**
 * The dashboard on the real database (the stack must be up).
 */
final class DashboardEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;

    public function testSupportGetsTheCatalogSectionAndNoSales(): void
    {
        $client = static::createClient();
        $this->seedCatalog();

        $this->get($client, self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('application/json', (string) $client->getResponse()->headers->get('Content-Type'));
        $body = $this->json($client->getResponse());
        self::assertSame(['productCount' => ['value' => 3, 'estimated' => true], 'categoryCount' => 2], $body['catalog']);
        self::assertSame(['catalog', 'queues', 'sales'], array_keys($body));
        self::assertNull($body['sales']);
    }

    /**
     * Every staff member has a dashboard; the catalogue numbers need their permission like every other part.
     */
    public function testWithoutTheViewOfProductsTheCatalogSectionIsNull(): void
    {
        $client = static::createClient();
        $this->seedCatalog();

        $this->get($client, self::staffWithPermissions([P::ORDERS_VIEW]));

        self::assertResponseStatusCodeSame(200);
        $body = $this->json($client->getResponse());
        self::assertNull($body['catalog']);
        $queues = $body['queues'];
        self::assertIsArray($queues);
        self::assertNull($queues['productsWithoutImages']);
        self::assertNotNull($queues['paidToShip']);
    }

    public function testTheDashboardOfAnAdministratorCarriesNoSystemStatus(): void
    {
        $client = static::createClient();
        $this->seedCatalog();

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['catalog', 'queues', 'sales'], array_keys($this->json($client->getResponse())));
    }

    public function testResponseIsNeverCached(): void
    {
        $client = static::createClient();

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Through the real provider and both query buses: the failure of the repository is wrapped by the handler's bus,
     * by the provider's bus, and must still come out as a 503.
     */
    #[DataProvider('staffRoles')]
    public function testLostDatabaseConnectionIsAServiceUnavailableProblem(string $role): void
    {
        $client = static::createClient();
        self::getContainer()->set(PostgresProductTableStatistics::class, new class implements ProductTableStatistics {
            public function estimatedProductCount(): ?int
            {
                $driverFailure = new class('SQLSTATE[08006] connection to server at "postgres" failed') extends \Exception implements DriverException {
                    public function getSQLState(): string
                    {
                        return '08006';
                    }
                };

                throw new ConnectionException($driverFailure, null);
            }

            public function refresh(): void
            {
                throw new \LogicException('Not used.');
            }
        });

        $this->get($client, self::staffWithRoles([$role]));

        $response = $client->getResponse();
        self::assertSame(503, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        self::assertSame(['type' => 'about:blank', 'title' => 'Service Unavailable', 'status' => 503], $this->json($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staffRoles(): iterable
    {
        yield 'Administrator' => [DefaultStaffRoles::ADMINISTRATOR];
        yield 'Obsługa klienta' => [DefaultStaffRoles::CUSTOMER_SERVICE];
    }

    public function testWithoutAnEstimateOfTheProductsTheCountIsNull(): void
    {
        $client = static::createClient();
        $this->seedCatalog();
        self::getContainer()->set(PostgresProductTableStatistics::class, new class implements ProductTableStatistics {
            public function estimatedProductCount(): ?int
            {
                return null;
            }

            public function refresh(): void
            {
                throw new \LogicException('Not used.');
            }
        });

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['productCount' => null, 'categoryCount' => 2], $this->json($client->getResponse())['catalog']);
    }

    public function testResponseMatchesTheDashboardSchemaOfTheExportedSpecification(): void
    {
        $client = static::createClient();
        $this->get($client, TestTokenFactory::staff(['admin']));

        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);
        self::assertArrayHasKey('/api/v1/admin/dashboard', $spec['paths']);
        self::assertIsArray($spec['components']);
        $schemas = $spec['components']['schemas'];
        self::assertIsArray($schemas);
        $body = $this->json($client->getResponse());

        $dashboard = $schemas['DashboardResponse'];
        self::assertIsArray($dashboard);
        self::assertIsArray($dashboard['properties']);
        self::assertEqualsCanonicalizing(array_keys($dashboard['properties']), array_keys($body));
    }

    private function seedCatalog(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $entityManager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $products = new DoctrineProductRepository($entityManager);

        $sport = CategoryFactory::createOne(['name' => 'Sport']);
        $categories->save($sport);
        $shoes = CategoryFactory::createOne(['name' => 'Buty', 'parent' => $sport]);
        $categories->save($shoes);

        $products->save(ProductFactory::createOne(['mainCategory' => $shoes, 'imageAlts' => ['Front']]), null, null, new \DateTimeImmutable());
        $products->save(ProductFactory::createOne(['mainCategory' => $shoes]), null, null, new \DateTimeImmutable());
        $products->save(ProductFactory::createOne(['mainCategory' => $sport]), null, null, new \DateTimeImmutable());
        // The number of products on the dashboard is the estimate of the statistics, which a mass change refreshes.
        $entityManager->getConnection()->executeStatement('ANALYZE catalog_product');
    }

    private function get(KernelBrowser $client, string $token): void
    {
        $client->request('GET', '/api/v1/admin/dashboard', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
