<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * POST /api/v1/admin/orders/{orderId}/return-restock on PostgreSQL (shop_test, rolled back after each test): the goods
 * of a returned order put back on the stock (P4 of docs/features/order-management/spec.md), the rule of the roles of the
 * voter before the body, then 404, 409 and the 422 of the domain. The receipt itself (movements, a deleted variant) is
 * tested on the handler (ChangeOrderStatusTest).
 */
final class RestockReturnEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;
    use RequiredKeyViolationsTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';
    private const string OTHER_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-0000000000ee';
    private const string UNKNOWN_RETURN = '0192f0c4-7c1a-7c4e-9a6e-0000000000cc';
    private const string UNKNOWN_WAREHOUSE = '0192f0c4-7c1a-7c4e-9a6e-0000000000dd';
    private const string CONFLICT_PREFIX = 'tag:piotrp321.github.io,2026:shop/problems/';

    public function testTheWarehouseRestocksPartOfTheReturnedPieces(): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $order = $this->restock($orderId, ['version' => 4, 'note' => ' Jedna para zniszczona ', 'lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff([DefaultStaffRoles::WAREHOUSE], 'marek'));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['returned', 5, false], [$order['status'], $order['version'], $order['canRestockReturn']]);
        self::assertIsArray($order['returns']);
        $return = $order['returns'][0];
        self::assertIsArray($return);
        $restock = $return['restock'];
        self::assertIsArray($restock);
        self::assertSame([TestTokenFactory::STAFF_ID, 'marek', 'Jedna para zniszczona'], [$restock['staffId'], $restock['staffUsername'], $restock['note']]);
        self::assertUtc($restock['restockedAt']);
        self::assertIsArray($timeline = $order['timeline']);
        self::assertSame([['type' => 'restock', 'returnId' => $return['returnId'], 'sequence' => 1, ...$restock]], array_values(array_filter($timeline, static fn (mixed $entry): bool => \is_array($entry) && 'restock' === $entry['type'])), 'the restock is on the timeline, with its return');
        self::assertIsArray($order['lines']);
        self::assertSame([1], array_column($order['lines'], 'restockedQuantity'));
        self::assertSame([4, 0], OrderingFixture::stock($this->connection, $variant));
    }

    public function testTheOrderTellsWhoMayRestockItAndWhatWasRestocked(): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $before = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertMatchesSchema('BackofficeOrder', $before);
        self::assertIsArray($before['returns']);
        self::assertIsArray($before['returns'][0]);
        self::assertSame([true, null], [$before['canRestockReturn'], $before['returns'][0]['restock']]);
        self::assertIsArray($before['lines']);
        self::assertSame([null], array_column($before['lines'], 'restockedQuantity'));
        self::assertFalse($this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['canRestockReturn']);

        $this->restock($orderId, ['version' => 4, 'note' => null, 'lines' => []], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(200);

        $after = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertFalse($after['canRestockReturn']);
        self::assertIsArray($after['returns']);
        self::assertIsArray($after['returns'][0]);
        self::assertIsArray($after['returns'][0]['restock']);
        self::assertNull($after['returns'][0]['restock']['note']);
        self::assertIsArray($after['lines']);
        self::assertSame([0], array_column($after['lines'], 'restockedQuantity'));
        self::assertSame([3, 0], OrderingFixture::stock($this->connection, $variant));
    }

    public function testAnotherNotationOfTheIdsRestocksTheSameOrderAndVariant(): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $order = $this->restock(strtoupper($orderId), ['version' => 4, 'note' => null, 'lines' => [['variantId' => strtoupper($variant), 'quantity' => 2]]], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($orderId, $order['orderId']);
        self::assertIsArray($order['lines']);
        self::assertSame([2], array_column($order['lines'], 'restockedQuantity'));
    }

    public function testThePiecesComeBackIntoTheChosenWarehouse(): void
    {
        [$orderId, $variant] = $this->returnedOrder();
        $second = '0193a000-0000-7000-8000-0000000000a2';
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'T-ZWROT', 'Magazyn zwrotów', 2, 1)", [$second]);

        $this->restock($orderId, ['version' => 4, 'warehouseId' => strtoupper($second), 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 2]]], self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([5, 0], OrderingFixture::stock($this->connection, $variant));
        self::assertSame(2, $this->connection->fetchOne('SELECT physical FROM inventory_warehouse_stock WHERE variant_id = ? AND warehouse_id = ?', [$variant, $second]));
        self::assertSame([[$second, 'return:'.$this->returnIdOf($orderId).':'.$variant]], $this->connection->fetchAllNumeric("SELECT warehouse_id, reference FROM inventory_stock_movement WHERE variant_id = ? AND type = 'receipt' AND source <> 'seed'", [$variant]));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function nonRestockers(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('nonRestockers')]
    public function testOnlyAdminAndTheWarehouseRestockAndTheRoleIsCheckedFirst(array $roles): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $this->assertProblem(403, $this->restock($orderId, ['version' => 4, 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff($roles)));
        $this->assertProblem(403, $this->restock($orderId, '{not json', self::staff($roles)));
        $this->assertProblem(403, $this->restock($orderId, ['version' => 'x'], self::staff($roles)));
        $this->assertProblem(403, $this->restock($orderId, 'version=4', self::staff($roles), 'text/plain'));
        $this->assertProblem(403, $this->restock(self::UNKNOWN_ORDER, ['version' => 4, 'note' => null, 'lines' => []], self::staff($roles)));

        $this->assertNothingRestocked($orderId, $variant);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownOrders(): iterable
    {
        yield 'an unknown order' => [self::UNKNOWN_ORDER];
        yield 'an id that is no UUID' => ['R-100001'];
        yield from InputValues::uuidsOutsideTheVersions();
    }

    #[DataProvider('unknownOrders')]
    public function testAnUnknownOrderIsA404BeforeAnyConflict(string $orderId): void
    {
        $this->assertProblem(404, $this->restock($orderId, ['version' => 99, 'note' => null, 'lines' => []], self::staff([DefaultStaffRoles::WAREHOUSE])));
    }

    public function testAnOrderThatIsNotReturnedIsAConflict(): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $this->assertConflict(self::CONFLICT_PREFIX.'return-not-restockable', 'Towar tego zamówienia nie czeka na przyjęcie na stan.', $this->restock($orderId, ['version' => 2, 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff([DefaultStaffRoles::WAREHOUSE])));
        self::assertSame([2], $this->connection->fetchFirstColumn('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testAStaleVersionIsAConflictAndChangesNothing(): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $this->assertConflict('about:blank', 'Zamówienie zostało w międzyczasie zmienione.', $this->restock($orderId, ['version' => 3, 'note' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        $this->assertNothingRestocked($orderId, $variant);
    }

    /**
     * @return iterable<string, array{list<array{variantId: string, quantity: int}>, string}>
     */
    public static function quantitiesTheOrderRefuses(): iterable
    {
        $range = 'Podaj liczbę sztuk od 0 do zwróconej ilości.';
        $foreign = 'Ten wariant nie należy do zamówienia.';
        yield 'more pieces than ordered' => [[['variantId' => '{variant}', 'quantity' => 3]], $range];
        yield 'the variant twice in two notations' => [[['variantId' => '{variant}', 'quantity' => 0], ['variantId' => '{VARIANT}', 'quantity' => 0]], $foreign];
        foreach (InputValues::uuidsOutsideTheVersions() as $name => [$uuid]) {
            yield 'a variant id that is a '.$name => [[['variantId' => $uuid, 'quantity' => 0]], $foreign];
        }
    }

    /**
     * @param list<array{variantId: string, quantity: int}> $lines
     */
    #[DataProvider('quantitiesTheOrderRefuses')]
    public function testQuantitiesOutsideTheLinesAreA422OfTheOrder(array $lines, string $detail): void
    {
        [$orderId, $variant] = $this->returnedOrder();
        $lines = array_map(static fn (array $line): array => ['variantId' => strtr($line['variantId'], ['{variant}' => $variant, '{VARIANT}' => strtoupper($variant)]), 'quantity' => $line['quantity']], $lines);

        $problem = $this->restock($orderId, ['version' => 4, 'note' => null, 'lines' => $lines], self::staff([DefaultStaffRoles::WAREHOUSE]));

        $this->assertProblem(422, $problem);
        self::assertSame($detail, $problem['detail'] ?? null);
        $this->assertNothingRestocked($orderId, $variant);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        $line = ['variantId' => self::OTHER_VARIANT, 'quantity' => 1];
        $body = ['version' => 4, 'note' => null];
        yield 'a null version' => [['version' => null, 'lines' => []] + $body, 'version'];
        yield 'version zero' => [['version' => 0, 'lines' => []] + $body, 'version'];
        yield 'a version as a string' => [['version' => '4', 'lines' => []] + $body, 'version'];
        yield 'a note over 500 characters' => [['note' => str_repeat('a', 501), 'lines' => []] + $body, 'note'];
        yield 'null lines' => [['lines' => null] + $body, 'lines'];
        yield 'lines as an object' => [['lines' => ['a' => $line]] + $body, 'lines'];
        yield 'more than 50 lines' => [['lines' => array_fill(0, 51, $line)] + $body, 'lines'];
        yield 'a line that is no object' => [['lines' => [1]] + $body, 'lines[0]'];
        yield 'a line without its variant' => [['lines' => [$line, ['quantity' => 1]]] + $body, 'lines[1].variantId'];
        yield 'a variant id that is no UUID' => [['lines' => [['variantId' => 'R-1', 'quantity' => 1]]] + $body, 'lines[0].variantId'];
        yield 'a variant id that is no text' => [['lines' => [['variantId' => 1, 'quantity' => 1]]] + $body, 'lines[0].variantId'];
        yield 'a line without its quantity' => [['lines' => [['variantId' => self::OTHER_VARIANT]]] + $body, 'lines[0].quantity'];
        yield 'a null quantity' => [['lines' => [['variantId' => self::OTHER_VARIANT, 'quantity' => null]]] + $body, 'lines[0].quantity'];
        yield 'a quantity as a string' => [['lines' => [['variantId' => self::OTHER_VARIANT, 'quantity' => '1']]] + $body, 'lines[0].quantity'];
        yield 'a negative quantity' => [['lines' => [['variantId' => self::OTHER_VARIANT, 'quantity' => -1]]] + $body, 'lines[0].quantity'];
        yield 'a quantity over 99' => [['lines' => [['variantId' => self::OTHER_VARIANT, 'quantity' => 100]]] + $body, 'lines[0].quantity'];
        yield 'a null warehouse' => [['warehouseId' => null, 'lines' => []] + $body, 'warehouseId'];
        yield 'a warehouse id that is no UUID' => [['warehouseId' => 'GLOWNY', 'lines' => []] + $body, 'warehouseId'];
        yield 'a warehouse id that is no text' => [['warehouseId' => 1, 'lines' => []] + $body, 'warehouseId'];
        yield 'an unknown warehouse' => [['warehouseId' => self::UNKNOWN_WAREHOUSE, 'lines' => [['variantId' => '{variant}', 'quantity' => 1]]] + $body, 'warehouseId'];
        yield 'an unknown warehouse with nothing to restock' => [['warehouseId' => self::UNKNOWN_WAREHOUSE, 'lines' => []] + $body, 'warehouseId'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsA422WithItsViolation(array $body, string $path): void
    {
        [$orderId, $variant] = $this->returnedOrder();
        if (\is_array($body['lines'] ?? null)) {
            $body['lines'] = array_map(static fn (mixed $line): mixed => \is_array($line) && '{variant}' === ($line['variantId'] ?? null) ? ['variantId' => $variant] + $line : $line, $body['lines']);
        }

        self::assertSame([$path], $this->violationPaths(422, $this->restock($orderId, $body, self::staff([DefaultStaffRoles::WAREHOUSE]))));
        $this->assertNothingRestocked($orderId, $variant);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedBodyKeys(): iterable
    {
        return self::omittedKeys(['returnId', 'version', 'warehouseId', 'note', 'lines']);
    }

    /**
     * @param list<string> $omitted
     */
    #[DataProvider('omittedBodyKeys')]
    public function testAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        [$orderId, $variant] = $this->returnedOrder();

        $problem = $this->postJson('/api/v1/admin/orders/'.$orderId.'/return-restock', self::bodyWithout(['returnId' => $this->returnIdOf($orderId), 'version' => 4, 'warehouseId' => Warehouse::MAIN_ID, 'note' => null, 'lines' => []], $omitted), self::staff([DefaultStaffRoles::WAREHOUSE]));

        $this->assertProblem(422, $problem);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        $this->assertNothingRestocked($orderId, $variant);
    }

    public function testABodyThatIsNoJsonIsA400AndAnotherMediaTypeA415(): void
    {
        [$orderId] = $this->returnedOrder();

        $this->assertProblem(400, $this->restock($orderId, '{"version": 4', self::staff([DefaultStaffRoles::WAREHOUSE])));
        $this->assertProblem(415, $this->restock($orderId, 'version=4', self::staff([DefaultStaffRoles::WAREHOUSE]), 'text/plain'));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        [$orderId] = $this->returnedOrder();

        $this->assertUnauthorized($this->restock($orderId, ['version' => 4, 'note' => null, 'lines' => []], null));
        $this->assertUnauthorized($this->restock($orderId, ['version' => 4, 'note' => null, 'lines' => []], TestTokenFactory::customer()));
    }

    private function assertNothingRestocked(string $orderId, string $variant): void
    {
        self::assertSame([4, null], $this->connection->fetchNumeric('SELECT version, (SELECT MAX(restocked_at) FROM ordering_order_return WHERE order_id = ordering_order.id) FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame([3, 0], OrderingFixture::stock($this->connection, $variant));
    }

    /**
     * A paid order of 2 units shipped and returned by staff: version 4, the goods waiting to be restocked, 3 of the
     * variant in stock (2 of 5 shipped).
     *
     * @return array{string, string} the id of the order and the variant
     */
    private function returnedOrder(): array
    {
        [$orderId, $variant] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 3, 'Paczka wróciła', 'kc-staff-1', 'anna'));
        $this->entityManager->clear();

        return [$orderId, $variant];
    }

    /**
     * The first return of the order, a UUID of no return for an order without one.
     */
    private function returnIdOf(string $orderId): string
    {
        $id = Uuid::isValid($orderId) ? $this->connection->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ? ORDER BY sequence LIMIT 1', [strtolower($orderId)]) : false;

        return \is_string($id) ? $id : self::UNKNOWN_RETURN;
    }

    /**
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function restock(string $orderId, array|string $body, ?string $token, string $contentType = 'application/json'): array
    {
        // The main warehouse and the first return of the order, unless the body names them.
        if (\is_array($body) && !\array_key_exists('warehouseId', $body)) {
            $body = ['warehouseId' => Warehouse::MAIN_ID] + $body;
        }
        if (\is_array($body) && !\array_key_exists('returnId', $body)) {
            $body = ['returnId' => $this->returnIdOf($orderId)] + $body;
        }

        return $this->postJson('/api/v1/admin/orders/'.$orderId.'/return-restock', $body, $token, $contentType);
    }
}
