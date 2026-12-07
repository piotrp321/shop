<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET, POST /api/v1/admin/warehouses and PUT /api/v1/admin/warehouses/{id} on PostgreSQL
 * (docs/features/warehouses/spec.md, M1, M2, M4; shop_test, rolled back after each test).
 */
final class WarehousesEndpointTest extends WebTestCase
{
    use Factories;
    use StockEndpointTestTrait;

    private const string PATH = '/api/v1/admin/warehouses';

    public function testListsEveryWarehouseByPriorityThenCode(): void
    {
        $b = $this->stored('T-B', 'Magazyn B', 5);
        $a = $this->stored('T-A', 'Magazyn A', 5);
        $first = $this->stored('T-Z', 'Magazyn Z', 1);

        $body = $this->send('GET', self::PATH);

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($body['items']);
        $codes = array_column($body['items'], 'code');
        self::assertSame(['GLOWNY', 'T-Z', 'T-A', 'T-B'], $codes);
        self::assertSame(
            ['warehouseId' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny', 'priority' => 1, 'version' => 1],
            $body['items'][0],
        );
        self::assertSame([$first, $a, $b], \array_slice(array_column($body['items'], 'warehouseId'), 1));
        $this->assertKeysMatchSchema($body['items'][0], 'WarehouseResponse');
        $this->assertPrivateAndNotStored();
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffRoles(): iterable
    {
        foreach (['admin', 'support', 'warehouse', 'marketing'] as $role) {
            yield $role => [[$role]];
        }
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testEveryStaffRoleCanListThem(array $roles): void
    {
        $this->send('GET', self::PATH, token: TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame(200);
    }

    public function testTheListNeedsAStaffRoleAndATokenOfThePanel(): void
    {
        $this->send('GET', self::PATH, token: TestTokenFactory::staff([]));
        $this->assertProblem(403);

        $this->send('GET', self::PATH, token: TestTokenFactory::customer());
        $this->assertUnauthorized();

        $this->send('GET', self::PATH, token: null);
        $this->assertUnauthorized();
    }

    public function testCreatesAWarehouseWithItsCodeUpperCase(): void
    {
        $body = $this->send('POST', self::PATH, ['code' => 'waw-1', 'name' => 'Magazyn Warszawa', 'priority' => 10]);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($body['warehouseId']);
        self::assertSame(['warehouseId' => $body['warehouseId'], 'code' => 'WAW-1', 'name' => 'Magazyn Warszawa', 'priority' => 10, 'version' => 1], $body);
        self::assertSame(self::PATH.'/'.$body['warehouseId'], $this->client->getResponse()->headers->get('Location'));
        self::assertSame(
            ['code' => 'WAW-1', 'name' => 'Magazyn Warszawa', 'priority' => 10],
            $this->connection->fetchAssociative('SELECT code, name, priority FROM inventory_warehouse WHERE id = ?', [$body['warehouseId']]),
        );
    }

    public function testACodeTakenInAnyLetterCaseIsAConflict(): void
    {
        $this->stored('T-WAW', 'Magazyn', 3);

        $problem = $this->send('POST', self::PATH, ['code' => 't-waw', 'name' => 'Drugi', 'priority' => 4]);

        $this->assertProblem(409);
        self::assertSame('Magazyn o tym kodzie już istnieje.', $problem['detail']);
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM inventory_warehouse WHERE upper(code) = 'T-WAW'"));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidWarehouses(): iterable
    {
        yield 'a code with a space' => [['code' => 'WAW 1', 'name' => 'Magazyn', 'priority' => 1], 'code'];
        yield 'a code that is too long' => [['code' => str_repeat('A', 21), 'name' => 'Magazyn', 'priority' => 1], 'code'];
        yield 'a blank name' => [['code' => 'WAW', 'name' => "\u{A0}", 'priority' => 1], 'name'];
        yield 'priority 0' => [['code' => 'WAW', 'name' => 'Magazyn', 'priority' => 0], 'priority'];
        yield 'priority as text' => [['code' => 'WAW', 'name' => 'Magazyn', 'priority' => '2'], 'priority'];
        yield 'no priority' => [['code' => 'WAW', 'name' => 'Magazyn'], 'priority'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidWarehouses')]
    public function testAnInvalidFieldIsA422AtTheField(array $body, string $field): void
    {
        $this->send('POST', self::PATH, $body);

        self::assertSame([$field], $this->violationPaths());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function readOnlyRoles(): iterable
    {
        yield 'support' => [['support']];
        yield 'marketing' => [['marketing']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('readOnlyRoles')]
    public function testOnlyTheAdministratorAndTheWarehouseCreateAndChangeThem(array $roles): void
    {
        $token = TestTokenFactory::staff($roles);
        $this->send('POST', self::PATH, ['code' => 'WAW', 'name' => 'Magazyn', 'priority' => 1], $token);
        $this->assertProblem(403);

        $this->send('PUT', self::PATH.'/'.Warehouse::MAIN_ID, ['name' => 'Inny', 'priority' => 1, 'version' => 1], $token);
        $this->assertProblem(403);
        self::assertSame('Magazyn główny', $this->connection->fetchOne('SELECT name FROM inventory_warehouse WHERE id = ?', [Warehouse::MAIN_ID]));
    }

    public function testTheWarehouseRoleCreatesOne(): void
    {
        $this->send('POST', self::PATH, ['code' => 'WAW', 'name' => 'Magazyn', 'priority' => 1], TestTokenFactory::staff(['warehouse']));

        self::assertResponseStatusCodeSame(201);
    }

    public function testChangesTheNameAndThePriorityOnTheVersionSeen(): void
    {
        $id = $this->stored('T-WAW', 'Magazyn', 3);

        $body = $this->send('PUT', self::PATH.'/'.strtoupper($id), ['name' => 'Magazyn Warszawa', 'priority' => 7, 'version' => 1]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['warehouseId' => $id, 'code' => 'T-WAW', 'name' => 'Magazyn Warszawa', 'priority' => 7, 'version' => 2], $body);
    }

    public function testAStaleVersionIsAConflictAndChangesNothing(): void
    {
        $id = $this->stored('T-WAW', 'Magazyn', 3);
        $this->send('PUT', self::PATH.'/'.$id, ['name' => 'Pierwsza', 'priority' => 3, 'version' => 1]);

        $this->send('PUT', self::PATH.'/'.$id, ['name' => 'Druga', 'priority' => 3, 'version' => 1]);

        $this->assertProblem(409);
        self::assertSame('Pierwsza', $this->connection->fetchOne('SELECT name FROM inventory_warehouse WHERE id = ?', [$id]));
    }

    public function testAnUnknownWarehouseIsNotFound(): void
    {
        $this->send('PUT', self::PATH.'/'.Uuid::v7(), ['name' => 'Magazyn', 'priority' => 1, 'version' => 1]);
        $this->assertProblem(404);

        $this->send('PUT', self::PATH.'/not-a-uuid', ['name' => 'Magazyn', 'priority' => 1, 'version' => 1]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Like every unknown key of a body of the panel, a code sent with a change is ignored.
     */
    public function testTheCodeCannotBeChanged(): void
    {
        $body = $this->send('PUT', self::PATH.'/'.Warehouse::MAIN_ID, ['code' => 'INNY', 'name' => 'Magazyn główny', 'priority' => 1, 'version' => 1]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('GLOWNY', $body['code']);
        self::assertSame('GLOWNY', $this->connection->fetchOne('SELECT code FROM inventory_warehouse WHERE id = ?', [Warehouse::MAIN_ID]));
    }

    private function stored(string $code, string $name, int $priority): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)',
            [$id, $code, $name, $priority],
        );

        return $id;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = 'admin'): array
    {
        $token = 'admin' === $token ? TestTokenFactory::staff(['admin']) : $token;
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $server, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
