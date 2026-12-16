<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreationKeyReused;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Idempotency-Key of the creations of the panel (docs/features/admin-idempotency/spec.md), tested once through the
 * creation of a delivery method; the other creations have a test of their wiring each. On PostgreSQL (shop_test, rolled
 * back after each test). The concurrency: AdminCreationsConcurrencyTest.
 */
final class AdminCreationIdempotencyTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const string PATH = '/api/v1/admin/delivery-methods';
    private const string OTHER_STAFF = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8a01';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->connection->executeStatement('DELETE FROM delivery_method');
    }

    public function testARepeatedRequestReturnsTheFirstObjectWithoutASecondObjectOrAuditEntry(): void
    {
        $token = TestTokenFactory::staff(['admin']);
        $first = $this->create('key-1', $this->body(), $token);
        self::assertResponseStatusCodeSame(201);

        $again = $this->create('key-1', $this->body(), $token);

        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->client->getResponse()->headers->get('Location'));
        self::assertSame($first, $again);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM delivery_method'));
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM backoffice_audit_entry WHERE resource_id = ?', [$first['id']]));
    }

    public function testTheSameKeyWithAnotherBodyIsAConflictThatCreatesNothingAndTellsNothingOfTheObject(): void
    {
        $token = TestTokenFactory::staff(['admin']);
        $first = $this->create('key-1', $this->body(), $token);

        $problem = $this->create('key-1', $this->body(['name' => 'Kurier ekspresowy']), $token);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(AdminCreationKeyReused::TYPE, $problem['type']);
        self::assertSame('Ten formularz został już zapisany z inną treścią. Nowy obiekt utwórz w nowym formularzu.', $problem['detail']);
        self::assertIsString($first['id']);
        self::assertStringNotContainsString($first['id'], (string) $this->client->getResponse()->getContent());
        self::assertSame(['Kurier standardowy'], $this->connection->fetchFirstColumn('SELECT name FROM delivery_method'));
    }

    public function testTheKeyBelongsToTheStaffMember(): void
    {
        $first = $this->create('key-1', $this->body(), TestTokenFactory::staff(['admin']));

        $other = $this->create('key-1', $this->body(['name' => 'Kurier B']), TestTokenFactory::staff(['admin'], ['sub' => self::OTHER_STAFF]));

        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($first['id'], $other['id']);
    }

    /**
     * A refused creation keeps nothing of its key: the form sends the corrected request with the same key.
     */
    public function testARefusedCreationLeavesTheKeyFree(): void
    {
        $token = TestTokenFactory::staff(['admin']);
        $this->create('key-1', $this->body(), $token);

        $this->create('key-2', $this->body(['name' => 'KURIER standardowy']), $token);
        self::assertResponseStatusCodeSame(409);
        $this->create('key-2', $this->body(['priceGross' => -1, 'name' => 'Inny']), $token);
        self::assertResponseStatusCodeSame(422);

        $corrected = $this->create('key-2', $this->body(['name' => 'Kurier ekspresowy']), $token);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Kurier ekspresowy', $corrected['name']);
    }

    /**
     * The permission of the route is checked on every request: a replay of a member who lost it is a 403.
     */
    public function testAReplayNeedsThePermissionAgain(): void
    {
        $claims = ['sub' => self::OTHER_STAFF];
        $this->create('key-1', $this->body(), self::staffWithPermissions([PermissionCatalog::SYSTEM_DELIVERY_METHODS_MANAGE], $claims));
        self::assertResponseStatusCodeSame(201);

        $this->create('key-1', $this->body(), self::staffWithPermissions([PermissionCatalog::SYSTEM_DELIVERY_METHODS_VIEW], $claims));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAMissingOrMalformedKeyIsABadRequestThatCreatesNothing(): void
    {
        $token = TestTokenFactory::staff(['admin']);
        foreach ([[null, 'Nagłówek Idempotency-Key jest wymagany.'], ['klucz ze spacją', 'Nieprawidłowy klucz żądania.'], [str_repeat('a', 101), 'Nieprawidłowy klucz żądania.']] as [$key, $message]) {
            $problem = $this->create($key, $this->body(), $token);

            self::assertResponseStatusCodeSame(400);
            self::assertSame([['propertyPath' => 'Idempotency-Key', 'title' => $message]], array_map(
                static fn (mixed $violation): array => \is_array($violation) ? ['propertyPath' => $violation['propertyPath'] ?? null, 'title' => $violation['title'] ?? null] : [],
                \is_array($problem['violations'] ?? null) ? $problem['violations'] : [],
            ));
        }
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM delivery_method'));
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function body(array $change = []): array
    {
        return [...[
            'name' => 'Kurier standardowy',
            'description' => 'Dostawa w 2–3 dni robocze',
            'priceGross' => 1999,
            'freeFromGross' => null,
            'active' => true,
            'position' => 10,
            'trackingUrlTemplate' => null,
            'kind' => 'courier',
        ], ...$change];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function create(?string $key, array $body, string $token): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request('POST', self::PATH, server: $server, content: json_encode($body, \JSON_THROW_ON_ERROR));
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
