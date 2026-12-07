<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/reservations/{reservationKey}/picking-plan on PostgreSQL (docs/features/warehouses/spec.md, R5;
 * shop_test, rolled back after each test).
 */
final class PickingPlanEndpointTest extends WebTestCase
{
    use Factories;
    use StockEndpointTestTrait;

    public function testEachLineIsTakenFromTheWarehousesInTheirOrder(): void
    {
        $krakow = $this->warehouse('T-KRK', 2);
        $gdansk = $this->warehouse('T-GDA', 3);
        $split = StockFixture::stock($this->connection, 9, reserved: 5, warehouses: [Warehouse::MAIN_ID => 2, $gdansk => 4, $krakow => 3]);
        $elsewhere = StockFixture::stock($this->connection, 6, reserved: 1, warehouses: [$gdansk => 6]);
        $key = (string) Uuid::v7();
        $this->reservation($key, 'active', [$split => 5, $elsewhere => 1]);

        $body = $this->get($key);

        self::assertResponseStatusCodeSame(200);
        $lines = [
            $split => ['variantId' => $split, 'quantity' => 5, 'warehouses' => [
                ['warehouseId' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny', 'quantity' => 2],
                ['warehouseId' => $krakow, 'code' => 'T-KRK', 'name' => 'Magazyn T-KRK', 'quantity' => 3],
            ]],
            $elsewhere => ['variantId' => $elsewhere, 'quantity' => 1, 'warehouses' => [
                ['warehouseId' => $gdansk, 'code' => 'T-GDA', 'name' => 'Magazyn T-GDA', 'quantity' => 1],
            ]],
        ];
        ksort($lines);
        self::assertSame(['lines' => array_values($lines)], $body);
        $this->assertKeysMatchSchema($body['lines'][0], 'PickingPlanLineResponse');
        $this->assertKeysMatchSchema($body['lines'][0]['warehouses'][0], 'PickingPlanWarehouseResponse');
        $this->assertPrivateAndNotStored();
    }

    /**
     * A plan is a preview read without a lock: a line whose warehouses hold less than it (the reservation was committed
     * between the reads) takes what they hold, and one they hold nothing of has no warehouse.
     */
    public function testALineTheWarehousesHoldLessOfTakesWhatTheyHold(): void
    {
        $short = StockFixture::stock($this->connection, 2);
        $none = StockFixture::stock($this->connection, 0);
        $key = (string) Uuid::v7();
        $this->reservation($key, 'active', [$short => 3, $none => 1]);

        $lines = $this->get($key)['lines'];

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($lines);
        $byVariant = array_column($lines, 'warehouses', 'variantId');
        self::assertSame([['warehouseId' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny', 'quantity' => 2]], $byVariant[$short]);
        self::assertSame([], $byVariant[$none]);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function reservationsWithoutAPlan(): iterable
    {
        yield 'released' => ['released'];
        yield 'committed' => ['committed'];
        yield 'unknown' => [null];
    }

    #[DataProvider('reservationsWithoutAPlan')]
    public function testAReservationThatIsNotActiveHasNoPlan(?string $status): void
    {
        $key = (string) Uuid::v7();
        if (null !== $status) {
            $this->reservation($key, $status, [StockFixture::stock($this->connection, 3) => 1]);
        }

        $this->get($key);

        $this->assertProblem(404);
    }

    public function testAKeyThatIsNotAReservationKeyIsNotFound(): void
    {
        $this->get('not%20a%20key');

        self::assertResponseStatusCodeSame(404);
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
        $key = (string) Uuid::v7();
        $this->reservation($key, 'active', [StockFixture::stock($this->connection, 3, reserved: 1) => 1]);

        $this->get($key, TestTokenFactory::staff($roles));

        self::assertResponseStatusCodeSame(200);
    }

    public function testWithoutATokenTheRequestIsUnauthorized(): void
    {
        $this->request((string) Uuid::v7(), null);

        $this->assertUnauthorized();
    }

    private function warehouse(string $code, int $priority): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)',
            [$id, $code, 'Magazyn '.$code, $priority],
        );

        return $id;
    }

    /**
     * @param array<string, int> $lines quantity by variant id
     */
    private function reservation(string $key, string $status, array $lines): void
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_reservation (reservation_key, status, created_at, updated_at) VALUES (?, ?, now(), now())',
            [$key, $status],
        );
        foreach ($lines as $variantId => $quantity) {
            $this->connection->executeStatement(
                'INSERT INTO inventory_reservation_line (reservation_key, variant_id, quantity) VALUES (?, ?, ?)',
                [$key, $variantId, $quantity],
            );
        }
    }

    /**
     * @return array<mixed>
     */
    private function get(string $key, ?string $token = null): array
    {
        return $this->request($key, 'Bearer '.($token ?? TestTokenFactory::staff(['admin'])));
    }

    /**
     * @return array<mixed>
     */
    private function request(string $key, ?string $authorization): array
    {
        $server = null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization];
        $this->client->request('GET', '/api/v1/admin/reservations/'.$key.'/picking-plan', server: $server);

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
