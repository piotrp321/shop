<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * /api/v1/admin/stock-transfers on PostgreSQL (docs/features/stock-transfers/spec.md, A1–A5, T1–T5; shop_test, rolled
 * back after each test).
 */
final class StockTransfersEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;
    use StockEndpointTestTrait;

    private const string PATH = '/api/v1/admin/stock-transfers';

    public function testCreatesATransferWithoutTouchingTheStock(): void
    {
        $destination = $this->warehouse();
        $variant = $this->stocked(['main' => 5]);

        $body = $this->create(['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $destination, 'note' => '  Uzupełnienie  ', 'lines' => [['variantId' => $variant, 'quantity' => 8]]]);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($body['transferId']);
        self::assertSame(self::PATH.'/'.$body['transferId'], $this->client->getResponse()->headers->get('Location'));
        self::assertIsString($body['number']);
        self::assertMatchesRegularExpression('/^MM-\d{6,}$/D', $body['number']);
        self::assertSame(['created', 'Uzupełnienie', 1, 1, 8], [$body['status'], $body['note'], $body['version'], $body['lineCount'], $body['totalQuantity']]);
        self::assertIsArray($body['lines']);
        self::assertIsArray($body['lines'][0]);
        self::assertIsArray($body['created']);
        self::assertSame($variant, $body['lines'][0]['variantId']);
        self::assertSame('wanda.magazyn', $body['created']['actorName']);
        self::assertNull($body['dispatched']);
        $this->assertKeysMatchSchema($body, 'StockTransferResponse');
        $this->assertKeysMatchSchema($body['lines'][0], 'StockTransferLineResponse');
        self::assertSame(5, $this->storedStock($variant)['physical'] ?? null);
        self::assertSame([], $this->movements($variant));
    }

    public function testTheSameCreationSentAgainAnswersTheFirstTransferAndAnotherBodyWithTheKeyIsRefused(): void
    {
        $destination = $this->warehouse();
        $variant = $this->stocked(['main' => 5]);
        $request = ['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $destination, 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 2]]];

        $first = $this->create($request, key: 'form-1');
        $again = $this->create($request, key: 'form-1');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($first['transferId'], $again['transferId']);

        $request['lines'][0]['quantity'] = 3;
        $this->create($request, key: 'form-1');
        $this->assertProblem(409);
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM inventory_stock_transfer WHERE idempotency_key = 'form-1'"));
    }

    public function testAMissingIdempotencyKeyIsABadRequest(): void
    {
        $this->create(['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $this->warehouse(), 'note' => null, 'lines' => [['variantId' => $this->variant(), 'quantity' => 1]]], key: null);

        self::assertSame(['Idempotency-Key'], $this->violationPaths(400));
    }

    /**
     * @return iterable<string, array{\Closure(string, string): array<string, mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        $body = static fn (string $destination, string $variant, mixed $lines = null): array => ['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $destination, 'note' => null, 'lines' => $lines ?? [['variantId' => $variant, 'quantity' => 1]]];

        yield 'the same warehouse' => [static fn (string $d, string $v): array => [...$body($d, $v), 'destinationWarehouseId' => strtoupper(Warehouse::MAIN_ID)], 'destinationWarehouseId'];
        yield 'an unknown warehouse' => [static fn (string $d, string $v): array => [...$body($d, $v), 'destinationWarehouseId' => (string) Uuid::v7()], 'destinationWarehouseId'];
        yield 'no lines' => [static fn (string $d, string $v): array => $body($d, $v, []), 'lines'];
        yield 'lines not a list' => [static fn (string $d, string $v): array => $body($d, $v, ['a' => 1]), 'lines'];
        yield 'too many lines' => [static fn (string $d, string $v): array => $body($d, $v, array_fill(0, 1001, ['variantId' => $v, 'quantity' => 1])), 'lines'];
        yield 'a quantity as a string' => [static fn (string $d, string $v): array => $body($d, $v, [['variantId' => $v, 'quantity' => '1']]), 'lines[0].quantity'];
        yield 'a quantity over the limit' => [static fn (string $d, string $v): array => $body($d, $v, [['variantId' => $v, 'quantity' => 1_000_001]]), 'lines[0].quantity'];
        yield 'a malformed variant' => [static fn (string $d, string $v): array => $body($d, $v, [['variantId' => 'garbage', 'quantity' => 1]]), 'lines[0].variantId'];
        yield 'a repeated variant' => [static fn (string $d, string $v): array => $body($d, $v, [['variantId' => $v, 'quantity' => 1], ['variantId' => strtoupper($v), 'quantity' => 2]]), 'lines[1].variantId'];
        yield 'an unknown variant' => [static fn (string $d, string $v): array => $body($d, $v, [['variantId' => $v, 'quantity' => 1], ['variantId' => (string) Uuid::v7(), 'quantity' => 2]]), 'lines[1].variantId'];
        yield 'a note with a control character' => [static fn (string $d, string $v): array => [...$body($d, $v), 'note' => "a\u{0000}b"], 'note'];
    }

    /**
     * @param \Closure(string, string): array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefusedAtItsField(\Closure $body, string $path): void
    {
        $this->create($body($this->warehouse(), $this->variant()));

        self::assertSame([$path], $this->violationPaths());
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM inventory_stock_transfer'));
    }

    public function testAMissingKeyIsRefused(): void
    {
        $this->create(['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $this->warehouse(), 'lines' => [['variantId' => $this->variant(), 'quantity' => 1]]]);

        self::assertSame(['note'], $this->violationPaths());
    }

    public function testDispatchTakesTheUnitsOutOfTheSourceThenReceiptPutsThemIntoTheDestination(): void
    {
        $destination = $this->warehouse();
        $variant = $this->stocked(['main' => 6]);
        $transfer = $this->transfer($destination, [$variant => 4]);

        $dispatched = $this->change($transfer['transferId'], 'dispatch', 1);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['in_transit', 2], [$dispatched['status'], $dispatched['version']]);
        self::assertIsArray($dispatched['dispatched']);
        self::assertSame(['physical' => 2, 'reserved' => 0], array_intersect_key((array) $this->storedStock($variant), ['physical' => 0, 'reserved' => 0]));
        self::assertSame([Warehouse::MAIN_ID => 2], $this->warehouses($variant));

        $received = $this->change($transfer['transferId'], 'receive', 2);

        self::assertSame(['received', 3], [$received['status'], $received['version']]);
        self::assertSame(6, $this->storedStock($variant)['physical'] ?? null);
        self::assertSame([Warehouse::MAIN_ID => 2, $destination => 4], $this->warehouses($variant));
        self::assertSame(
            [['transfer_out', -4, $transfer['number'], 'wanda.magazyn'], ['transfer_in', 4, $transfer['number'], 'wanda.magazyn']],
            array_map(static fn (array $m): array => [$m['type'], $m['physical_delta'], $m['reference'], $m['actor_name']], $this->movements($variant)),
        );
    }

    public function testTheHistoryOfTheVariantShowsTheTransferMovements(): void
    {
        $variant = $this->stocked(['main' => 6]);
        $transfer = $this->transfer($this->warehouse(), [$variant => 4]);
        $this->change($transfer['transferId'], 'dispatch', 1);

        $history = $this->send('GET', '/api/v1/admin/variants/'.$variant.'/stock-history');

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($history['items']);
        // The receipt of the fixture is stamped by the clock of the database, so only the type picks the movement.
        $out = array_values(array_filter($history['items'], static fn (mixed $item): bool => \is_array($item) && 'transfer_out' === $item['type']));
        self::assertCount(1, $out);
        self::assertIsArray($out[0]['warehouse']);
        self::assertSame([$transfer['number'], -4, Warehouse::MAIN_ID], [$out[0]['reference'], $out[0]['physicalDelta'], $out[0]['warehouse']['warehouseId']]);
    }

    public function testTheStockListCountsTheUnitsOfDispatchedTransfersInTransitInAllAndInTheDestinationScope(): void
    {
        $destination = $this->warehouse();
        $other = $this->warehouse();
        $variant = $this->stocked(['main' => 9]);
        $this->transfer($destination, [$variant => 1]);
        $toDestination = $this->transfer($destination, [$variant => 4]);
        $toOther = $this->transfer($other, [$variant => 2]);
        $this->change($toDestination['transferId'], 'dispatch', 1);
        $this->change($toOther['transferId'], 'dispatch', 1);
        $productId = $this->connection->fetchOne('SELECT product_id FROM catalog_product_variant WHERE id = ?', [$variant]);
        \assert(\is_string($productId));

        $all = $this->send('GET', '/api/v1/admin/stock?productId='.$productId);
        $main = $this->send('GET', '/api/v1/admin/stock?productId='.$productId.'&warehouseId='.Warehouse::MAIN_ID);
        $inDestination = $this->send('GET', '/api/v1/admin/stock?productId='.$productId.'&warehouseId='.$destination);

        // A created transfer is not on its way yet; the stock of all warehouses keeps its reservations (D7 B).
        $variantOf = static function (array $list): array {
            $items = $list['items'] ?? null;
            \assert(\is_array($items) && \is_array($items[0] ?? null) && \is_array($items[0]['variants'] ?? null) && \is_array($items[0]['variants'][0] ?? null));

            return $items[0]['variants'][0];
        };
        [$a, $m, $d] = [$variantOf($all), $variantOf($main), $variantOf($inDestination)];
        self::assertSame([6, null, 3], [$a['inTransit'], $a['warehouse'], \is_array($a['stock']) ? $a['stock']['physical'] : null]);
        self::assertSame([0, ['physical' => 3, 'level' => 'low_stock']], [$m['inTransit'], $m['warehouse']]);
        self::assertSame([4, ['physical' => 0, 'level' => 'out_of_stock']], [$d['inTransit'], $d['warehouse']]);
    }

    public function testTheStockListRefusesAWarehouseWithALevelABadWarehouseIdAndAnUnknownWarehouse(): void
    {
        $this->send('GET', '/api/v1/admin/stock?level=low_stock&warehouseId='.Warehouse::MAIN_ID);
        self::assertResponseStatusCodeSame(400);
        $this->send('GET', '/api/v1/admin/stock?warehouseId=abc');
        self::assertResponseStatusCodeSame(400);
        $this->send('GET', '/api/v1/admin/stock?warehouseId[]=x');
        self::assertResponseStatusCodeSame(400);
        $this->send('GET', '/api/v1/admin/stock?warehouseId='.Uuid::v7());
        self::assertResponseStatusCodeSame(404);
    }

    public function testCancellingATransferInTransitPutsTheUnitsBackIntoTheSource(): void
    {
        $variant = $this->stocked(['main' => 6]);
        $transfer = $this->transfer($this->warehouse(), [$variant => 4]);
        $this->change($transfer['transferId'], 'dispatch', 1);

        $cancelled = $this->change($transfer['transferId'], 'cancel', 2);

        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame([Warehouse::MAIN_ID => 6], $this->warehouses($variant));
        self::assertSame(['transfer_out', 'transfer_in'], array_column($this->movements($variant), 'type'));
    }

    public function testCancellingACreatedTransferChangesNoStock(): void
    {
        $variant = $this->stocked(['main' => 6]);
        $transfer = $this->transfer($this->warehouse(), [$variant => 4]);

        $this->change($transfer['transferId'], 'cancel', 1);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->movements($variant));
    }

    /**
     * Each line at most the units of the source and at most the available units; every shortage is listed and
     * nothing is taken out.
     */
    public function testADispatchWithShortagesListsThemAllAndTakesNothing(): void
    {
        $other = $this->warehouse();
        $enough = $this->stocked(['main' => 5]);
        $elsewhere = $this->stocked(['main' => 1, 'other' => 9], $other);
        $reserved = $this->stocked(['main' => 4], reserved: 3);
        $transfer = $this->transfer($this->warehouse(), [$enough => 5, $elsewhere => 2, $reserved => 2]);

        $problem = $this->change($transfer['transferId'], 'dispatch', 1);

        $this->assertProblem(409);
        self::assertSame('tag:piotrp321.github.io,2026:shop/problems/transfer-shortage', $problem['type']);
        self::assertIsArray($problem['shortages']);
        $shortages = array_column($problem['shortages'], null, 'variantId');
        self::assertEqualsCanonicalizing([$elsewhere, $reserved], array_keys($shortages));
        self::assertIsArray($shortages[$elsewhere]);
        self::assertIsArray($shortages[$reserved]);
        self::assertIsString($shortages[$reserved]['sku']);
        self::assertSame([2, 1], [$shortages[$elsewhere]['requested'], $shortages[$elsewhere]['available']]);
        self::assertSame([2, 1], [$shortages[$reserved]['requested'], $shortages[$reserved]['available']]);
        foreach ([$enough, $elsewhere, $reserved] as $variant) {
            self::assertSame([], $this->movements($variant));
        }
        self::assertSame('created', $this->connection->fetchOne('SELECT status FROM inventory_stock_transfer WHERE id = ?', [$transfer['transferId']]));
    }

    /**
     * @return iterable<string, array{list<array{string, int}>, string, int}>
     */
    public static function refusedChanges(): iterable
    {
        yield 'a stale version' => [[], 'dispatch', 2];
        yield 'receive a created transfer' => [[], 'receive', 1];
        yield 'dispatch twice' => [[['dispatch', 1]], 'dispatch', 2];
        yield 'cancel a received transfer' => [[['dispatch', 1], ['receive', 2]], 'cancel', 3];
    }

    /**
     * @param list<array{string, int}> $before
     */
    #[DataProvider('refusedChanges')]
    public function testARefusedChangeIsAConflict(array $before, string $transition, int $version): void
    {
        $variant = $this->stocked(['main' => 6]);
        $transfer = $this->transfer($this->warehouse(), [$variant => 4]);
        foreach ($before as [$done, $at]) {
            $this->change($transfer['transferId'], $done, $at);
            self::assertResponseStatusCodeSame(200);
        }
        $movements = $this->movements($variant);

        $this->change($transfer['transferId'], $transition, $version);

        $this->assertProblem(409);
        self::assertSame($movements, $this->movements($variant));
    }

    public function testAnInvalidStatusChangeIsRefusedAtItsField(): void
    {
        $transfer = $this->transfer($this->warehouse(), [$this->stocked(['main' => 1]) => 1]);

        $this->send('POST', self::PATH.'/'.$transfer['transferId'].'/status-changes', ['transition' => 'ship', 'version' => '1']);

        self::assertSame(['transition', 'version'], $this->violationPaths());
    }

    public function testAnUnknownTransferIsNotFound(): void
    {
        $this->send('GET', self::PATH.'/'.Uuid::v7());
        $this->assertProblem(404);

        $this->send('POST', self::PATH.'/'.Uuid::v7().'/status-changes', ['transition' => 'dispatch', 'version' => 1]);
        $this->assertProblem(404);
    }

    public function testListsTheTransfersNewestFirstByStatusAndWarehouseWithPages(): void
    {
        $other = $this->warehouse();
        $third = $this->warehouse();
        $variant = $this->stocked(['main' => 10]);
        $first = $this->transfer($other, [$variant => 1]);
        $second = $this->transfer($third, [$variant => 1]);
        $third = $this->transfer($other, [$variant => 1]);
        $this->change($second['transferId'], 'dispatch', 1);

        $page = $this->send('GET', self::PATH.'?perPage=2');
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($page['items']);
        self::assertSame([$third['transferId'], $second['transferId']], array_column($page['items'], 'transferId'));
        self::assertIsArray($page['items'][0]);
        $this->assertKeysMatchSchema($page['items'][0], 'StockTransferSummaryResponse');
        $this->assertPrivateAndNotStored();
        self::assertIsString($page['next']);
        $next = $this->send('GET', self::PATH.'?perPage=2&after='.$page['next']);
        self::assertSame([$first['transferId']], array_column((array) $next['items'], 'transferId'));
        self::assertNull($next['next']);

        $inTransit = $this->send('GET', self::PATH.'?status=in_transit');
        self::assertSame([$second['transferId']], array_column((array) $inTransit['items'], 'transferId'));
        $ofOther = $this->send('GET', self::PATH.'?warehouseId='.strtoupper($other));
        self::assertSame([$third['transferId'], $first['transferId']], array_column((array) $ofOther['items'], 'transferId'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'status' => ['status=sent'];
        yield 'warehouseId' => ['warehouseId=garbage'];
        yield 'after' => ['after=0'];
        yield 'perPage' => ['perPage=101'];
    }

    #[DataProvider('invalidQueries')]
    public function testAnInvalidListQueryIsABadRequest(string $query): void
    {
        $this->send('GET', self::PATH.'?'.$query);

        self::assertSame([explode('=', $query)[0]], $this->violationPaths(400));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function rolesAndStatuses(): iterable
    {
        yield 'admin' => [[DefaultStaffRoles::ADMINISTRATOR], 201];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE], 201];
        yield 'marketing' => [[DefaultStaffRoles::MARKETING], 403];
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE], 403];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesAndStatuses')]
    public function testOnlyAnAdministratorOrTheWarehouseCreatesAndChangesTransfers(array $roles, int $status): void
    {
        $variant = $this->stocked(['main' => 3]);
        $destination = $this->warehouse();
        $token = self::staffWithRoles($roles);

        $this->create(['sourceWarehouseId' => Warehouse::MAIN_ID, 'destinationWarehouseId' => $destination, 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]], $token);
        self::assertResponseStatusCodeSame($status);

        $transfer = $this->transfer($destination, [$variant => 1]);
        // The transfer was created by the warehouse, which replaced the access of the same staff member.
        $token = self::staffWithRoles($roles);
        $this->send('POST', self::PATH.'/'.$transfer['transferId'].'/status-changes', ['transition' => 'dispatch', 'version' => 1], $token);
        self::assertResponseStatusCodeSame(201 === $status ? 200 : 403);

        $this->send('GET', self::PATH, token: $token);
        self::assertResponseStatusCodeSame(200);
        $this->send('GET', self::PATH.'/'.$transfer['transferId'], token: $token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testACustomerTokenIsRefused(): void
    {
        $this->send('GET', self::PATH, token: TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(401);
    }

    private function warehouse(): string
    {
        $id = (string) Uuid::v7();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, 5, 1)',
            [$id, 'T-'.strtoupper(bin2hex(random_bytes(4))), 'Magazyn testu'],
        );

        return $id;
    }

    /**
     * @param array{main?: int, other?: int} $units
     *
     * @return string a Catalog variant with the units in the main and the other warehouse
     */
    private function stocked(array $units, ?string $other = null, int $reserved = 0): string
    {
        [$productId, $variantId] = $this->productWithVariant();
        $warehouses = [Warehouse::MAIN_ID => $units['main'] ?? 0];
        if (null !== $other) {
            $warehouses[$other] = $units['other'] ?? 0;
        }
        StockFixture::stock($this->connection, array_sum($warehouses), $reserved, variantId: $variantId, productId: $productId, warehouses: $warehouses);

        return $variantId;
    }

    /**
     * @param array<string, int> $lines
     *
     * @return array{transferId: string, number: string}
     */
    private function transfer(string $destination, array $lines): array
    {
        $body = $this->create([
            'sourceWarehouseId' => Warehouse::MAIN_ID,
            'destinationWarehouseId' => $destination,
            'note' => null,
            'lines' => array_map(static fn (string $variant, int $quantity): array => ['variantId' => $variant, 'quantity' => $quantity], array_keys($lines), $lines),
        ]);
        self::assertResponseStatusCodeSame(201);
        \assert(\is_string($body['transferId']) && \is_string($body['number']));

        return ['transferId' => $body['transferId'], 'number' => $body['number']];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function create(array $body, ?string $token = null, ?string $key = 'auto'): array
    {
        $token ??= self::staffWithRoles([DefaultStaffRoles::WAREHOUSE], ['preferred_username' => 'wanda.magazyn']);
        $headers = null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => 'auto' === $key ? 'form:'.Uuid::v7() : $key];

        return $this->post(self::PATH, json_encode($body, \JSON_THROW_ON_ERROR), $token, $headers);
    }

    /**
     * @return array<mixed>
     */
    private function change(string $transferId, string $transition, int $version): array
    {
        return $this->send('POST', self::PATH.'/'.$transferId.'/status-changes', ['transition' => $transition, 'version' => $version]);
    }

    /**
     * @return array<string, int> units by warehouse id
     */
    private function warehouses(string $variantId): array
    {
        $rows = $this->connection->fetchAllKeyValue('SELECT warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id = ? AND physical > 0 ORDER BY warehouse_id', [$variantId]);
        ksort($rows);
        $sorted = [];
        foreach ($rows as $id => $units) {
            \assert(\is_int($units));
            $sorted[(string) $id] = $units;
        }

        return $sorted;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $token ??= self::staffWithRoles([DefaultStaffRoles::WAREHOUSE], ['preferred_username' => 'wanda.magazyn']);
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
