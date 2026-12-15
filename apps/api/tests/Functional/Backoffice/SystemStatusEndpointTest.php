<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Tests\Support\MessengerRows;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /admin/system` on the real database and probes (the stack must be up).
 */
final class SystemStatusEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const array SERVICES = ['postgres', 'redis', 'elasticsearch', 'rabbitmq', 'keycloak', 'garage', 'imgproxy', 'mailpit'];

    public function testAdminGetsAllServicesInTheFixedOrderAndNoBusinessData(): void
    {
        $client = static::createClient();

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        $system = $this->json($client->getResponse());
        self::assertSame(['release', 'services', 'queues', 'messages'], array_keys($system));
        self::assertTrue(null === $system['release'] || \is_string($system['release']));
        self::assertIsArray($system['services']);
        self::assertSame(self::SERVICES, array_column($system['services'], 'name'));
        foreach ($system['services'] as $service) {
            self::assertIsArray($service);
            self::assertSame(['name', 'status', 'latencyMs'], array_keys($service));
            self::assertSame('up', $service['status'], \sprintf('%s should be up', \is_string($service['name']) ? $service['name'] : '?'));
            self::assertIsInt($service['latencyMs']);
        }
        self::assertIsArray($system['queues']);
        foreach ($system['queues'] as $queue) {
            self::assertIsArray($queue);
            self::assertSame(['name', 'messages'], array_keys($queue));
        }
    }

    public function testTheStatusNeedsItsPermission(): void
    {
        $client = static::createClient();

        $this->get($client, self::staffWithPermissions([PermissionCatalog::SYSTEM_STATUS_VIEW]));
        self::assertResponseStatusCodeSame(200);

        foreach ([DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::MARKETING] as $role) {
            $this->get($client, self::staffWithRoles([$role]));

            self::assertResponseStatusCodeSame(403, $role);
        }
    }

    public function testAnonymousIsRefused(): void
    {
        $client = static::createClient();

        $client->request('GET', '/api/v1/admin/system');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAdminGetsTheMessagesOfTheQueuesInTheDatabase(): void
    {
        $client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        MessengerRows::clear($connection);
        MessengerRows::add($connection, 'failed', new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('2026-11-19 08:30:00 UTC'));
        MessengerRows::add($connection, 'failed', new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable('2026-11-20 08:30:00 UTC'));
        MessengerRows::add($connection, 'outbox', new \DateTimeImmutable('-90 seconds'), times: 2);
        MessengerRows::add($connection, 'scheduled', new \DateTimeImmutable('-3 seconds'), new \DateTimeImmutable('-35 minutes'));
        MessengerRows::add($connection, 'scheduled', new \DateTimeImmutable('+20 minutes'));
        MessengerRows::add($connection, 'jobs', new \DateTimeImmutable('-20 minutes'));

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        $messages = $this->json($client->getResponse())['messages'];
        self::assertIsArray($messages);
        self::assertSame(['healthy', 'failed', 'transports'], array_keys($messages));
        self::assertFalse($messages['healthy']);
        self::assertSame(['count' => 2, 'capped' => false, 'oldestAt' => '2026-11-19T08:30:00+00:00'], $messages['failed']);
        $byName = [];
        self::assertIsArray($messages['transports']);
        foreach ($messages['transports'] as $transport) {
            self::assertIsArray($transport);
            self::assertIsString($transport['name']);
            $byName[$transport['name']] = $transport;
        }
        self::assertSame(['outbox', 'scheduled', 'payment_simulator', 'promotions', 'jobs', 'indexing_finalize'], array_keys($byName));
        self::assertSame(['name', 'ready', 'capped', 'oldestReadyAgeSeconds', 'stalled'], array_keys($byName['outbox']));
        self::assertSame(['ready' => 2, 'capped' => false, 'stalled' => false], array_intersect_key($byName['outbox'], array_flip(['ready', 'capped', 'stalled'])));
        self::assertEqualsWithDelta(90, $byName['outbox']['oldestReadyAgeSeconds'], 5);
        self::assertSame(['ready' => 1, 'capped' => false, 'stalled' => false], array_intersect_key($byName['scheduled'], array_flip(['ready', 'capped', 'stalled'])), 'the delayed message that is not due is not ready; the due one has just become');
        self::assertSame(['ready' => 0, 'capped' => false, 'oldestReadyAgeSeconds' => null, 'stalled' => false], array_diff_key($byName['promotions'], ['name' => true]));
        self::assertSame(['ready' => 1, 'capped' => false, 'stalled' => true], array_intersect_key($byName['jobs'], array_flip(['ready', 'capped', 'stalled'])));
        self::assertEqualsWithDelta(1200, $byName['jobs']['oldestReadyAgeSeconds'], 5);
    }

    public function testResponseIsNeverCached(): void
    {
        $client = static::createClient();

        $this->get($client, TestTokenFactory::staff(['admin']));

        self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testResponseMatchesTheSchemaOfTheExportedSpecification(): void
    {
        $client = static::createClient();
        $this->get($client, TestTokenFactory::staff(['admin']));

        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['paths']);
        self::assertArrayHasKey('/api/v1/admin/system', $spec['paths']);
        self::assertIsArray($spec['components']);
        $schemas = $spec['components']['schemas'];
        self::assertIsArray($schemas);
        $schema = $schemas['SystemStatusResponse'];
        self::assertIsArray($schema);
        self::assertIsArray($schema['properties']);
        self::assertEqualsCanonicalizing(array_keys($schema['properties']), array_keys($this->json($client->getResponse())));
    }

    private function get(KernelBrowser $client, string $token): void
    {
        $client->request('GET', '/api/v1/admin/system', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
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
