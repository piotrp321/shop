<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/variants/{variantId}/stock/warehouses on PostgreSQL (docs/features/warehouses/spec.md, S5;
 * shop_test, rolled back after each test).
 */
final class VariantWarehouseStockEndpointTest extends WebTestCase
{
    use Factories;
    use StockEndpointTestTrait;

    public function testListsTheWarehousesOfTheVariantInTheirOrder(): void
    {
        $variantId = $this->variant();
        $second = (string) Uuid::v7();
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'T-WAW', 'Warszawa', 2, 1)", [$second]);
        StockFixture::stock($this->connection, 7, variantId: $variantId, warehouses: [$second => 4, Warehouse::MAIN_ID => 3]);
        StockFixture::stock($this->connection, 9);

        $body = $this->get($variantId);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items' => [
            ['warehouseId' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny', 'physical' => 3],
            ['warehouseId' => $second, 'code' => 'T-WAW', 'name' => 'Warszawa', 'physical' => 4],
        ]], $body);
        $this->assertKeysMatchSchema($body['items'][0], 'VariantWarehouseStockResponse');
        $this->assertPrivateAndNotStored();
    }

    public function testAVariantWithoutStockHasNoWarehouseInAnyNotationOfItsId(): void
    {
        $variantId = $this->variant();

        self::assertSame(['items' => []], $this->get($variantId));
        foreach (InputValues::equivalentUuidForms($variantId) as [$notation]) {
            self::assertSame(['items' => []], $this->get($notation));
        }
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
    public function testEveryStaffRoleCanReadIt(array $roles): void
    {
        $this->get($this->variant(), TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame(200);
    }

    public function testWithoutATokenTheRequestIsUnauthorized(): void
    {
        $this->request($this->variant(), null);

        $this->assertUnauthorized();
    }

    public function testAnUnknownVariantAndAnIdThatIsNotAUuidAreNotFound(): void
    {
        $this->get((string) Uuid::v7());
        $this->assertProblem(404);

        $this->get('not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<mixed>
     */
    private function get(string $variantId, ?string $token = null): array
    {
        return $this->request($variantId, 'Bearer '.($token ?? TestTokenFactory::staff(['admin'])));
    }

    /**
     * @return array<mixed>
     */
    private function request(string $variantId, ?string $authorization): array
    {
        $server = null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization];
        $this->client->request('GET', '/api/v1/admin/variants/'.$variantId.'/stock/warehouses', server: $server);

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
