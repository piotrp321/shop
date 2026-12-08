<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Inventory\Application\Query\PickingPlanNotFound;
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

/**
 * POST /api/v1/admin/orders/{orderId}/status-changes on PostgreSQL (shop_test, rolled back after each test): the
 * transitions with their effects, the rule of the roles of the voter, the strict body, and the order of the checks
 * (401, 403 to see orders, 400/415/422 of the body, 403 of the transition, 404, 409).
 */
final class ChangeOrderStatusEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;
    use RequiredKeyViolationsTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';
    private const string CONFLICT_PREFIX = 'tag:piotrp321.github.io,2026:shop/problems/';
    private const string MAIN = Warehouse::MAIN_ID;
    private const string SECOND = '0193a000-0000-7000-8000-0000000000b2';

    public function testTheWarehouseShipsAPaidOrderAndTheStockLeaves(): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => ' Kurier DPD '], self::staff(['warehouse'], 'marek'));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['shipped', 3, ['deliver'], false], [$order['status'], $order['version'], $order['allowedTransitions'], $order['canCompleteRefund']]);
        self::assertUtc($order['shippedAt']);
        self::assertIsArray($order['history']);
        self::assertSame(
            ['from' => 'paid', 'to' => 'shipped', 'actorType' => 'staff', 'staffId' => TestTokenFactory::STAFF_ID, 'staffUsername' => 'marek', 'note' => 'Kurier DPD'],
            array_diff_key((array) end($order['history']), ['occurredAt' => 1]),
            'the staff member of the token, the note trimmed',
        );
        self::assertSame([3, 0], OrderingFixture::stock($this->connection, $variant), 'the reservation is committed');
        self::assertSame(['shipped', 3], $this->stored($orderId));
    }

    public function testAShipmentTakesTheUnitsExactlyFromTheWarehousesOfThePlan(): void
    {
        [$orderId, $variant] = $this->paidOrder();
        $second = $this->secondWarehouseWith($variant, 3);

        $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => null, 'picking' => [
            ['variantId' => strtoupper($variant), 'warehouseId' => strtoupper($second), 'quantity' => 1],
            ['variantId' => $variant, 'warehouseId' => self::MAIN, 'quantity' => 1],
        ]], self::staff(['warehouse']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([self::MAIN => 1, $second => 2], $this->warehouseUnits($variant), 'not the order of the warehouses: the plan');
        self::assertSame([3, 0], OrderingFixture::stock($this->connection, $variant));
        self::assertSame(
            [[self::MAIN, -1], [$second, -1]],
            $this->connection->fetchAllNumeric("SELECT warehouse_id, physical_delta FROM inventory_stock_movement WHERE variant_id = ? AND type = 'commit' ORDER BY warehouse_id", [$variant]),
        );
    }

    /**
     * R6: the plan of another variant or number of units than the line, or one that takes more than a warehouse holds.
     *
     * @return iterable<string, array{\Closure(string): list<array{variantId: string, warehouseId: string, quantity: int}>}>
     */
    public static function plansThatNoLongerFit(): iterable
    {
        yield 'fewer units than the line' => [static fn (string $variant): array => [['variantId' => $variant, 'warehouseId' => self::MAIN, 'quantity' => 1]]];
        yield 'more units than the line' => [static fn (string $variant): array => [['variantId' => $variant, 'warehouseId' => self::MAIN, 'quantity' => 3]]];
        yield 'another variant' => [static fn (string $variant): array => [['variantId' => $variant, 'warehouseId' => self::MAIN, 'quantity' => 2], ['variantId' => self::UNKNOWN_ORDER, 'warehouseId' => self::MAIN, 'quantity' => 1]]];
        yield 'more than the warehouse holds' => [static fn (string $variant): array => [['variantId' => $variant, 'warehouseId' => self::SECOND, 'quantity' => 2]]];
        yield 'an unknown warehouse' => [static fn (string $variant): array => [['variantId' => $variant, 'warehouseId' => self::UNKNOWN_ORDER, 'quantity' => 2]]];
    }

    /**
     * @param \Closure(string): list<array{variantId: string, warehouseId: string, quantity: int}> $plan
     */
    #[DataProvider('plansThatNoLongerFit')]
    public function testAPlanThatNoLongerFitsIsAConflictAndChangesNothing(\Closure $plan): void
    {
        [$orderId, $variant] = $this->paidOrder();
        $this->secondWarehouseWith($variant, 1);

        $problem = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => null, 'picking' => $plan($variant)], self::staff(['warehouse']));

        $this->assertConflict(self::CONFLICT_PREFIX.'picking-plan-changed', 'Plan kompletacji się zmienił. Odśwież zamówienie.', $problem);
        self::assertSame(['paid', 2], $this->stored($orderId));
        self::assertSame([5, 2], OrderingFixture::stock($this->connection, $variant), 'the reservation stays');
        self::assertSame([self::MAIN => 4, self::SECOND => 1], $this->warehouseUnits($variant));
    }

    public function testSupportCancelsAPaidOrderWithANoteAndARefundIsDue(): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'cancel', 'version' => 2, 'note' => 'Klient zrezygnował'], self::staff(['support']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['cancelled', 'staff', 3, [], true], [$order['status'], $order['cancellationReason'], $order['version'], $order['allowedTransitions'], $order['canCompleteRefund']]);
        self::assertIsArray($order['refund']);
        self::assertSame([24_600, false, null], [$order['refund']['amount'], $order['refund']['overdue'], $order['refund']['completedAt']]);
        self::assertSame([5, 0], OrderingFixture::stock($this->connection, $variant), 'the reservation is released');
    }

    public function testDeliverAndReturnByAnAdministrator(): void
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));

        $delivered = $this->change($orderId, ['transition' => 'deliver', 'version' => 3, 'note' => '   '], self::staff(['admin']));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['delivered', ['return']], [$delivered['status'], $delivered['allowedTransitions']]);
        self::assertIsArray($delivered['history']);
        self::assertNull(((array) end($delivered['history']))['note'], 'a blank note is no note');

        $returned = $this->change($orderId, ['transition' => 'return', 'version' => 4, 'note' => 'Zwrot towaru'], self::staff(['admin']));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['returned', 5, [], true], [$returned['status'], $returned['version'], $returned['allowedTransitions'], $returned['canCompleteRefund']]);
    }

    public function testAPartialReturnRefundsTheReturnedPiecesWithoutTheDeliveryAndKeepsTheirQuantities(): void
    {
        [$orderId, $variant] = $this->shippedOrder(1_999);

        $order = $this->change($orderId, ['transition' => 'return', 'version' => 3, 'note' => 'Zwrot jednej pary', 'lines' => [['variantId' => strtoupper($variant), 'quantity' => 1]]], self::staff(['support']));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertIsArray($order['refund']);
        self::assertSame(['returned', 12_300], [$order['status'], $order['refund']['amount']], 'one of two pieces, the delivery stays with the shop');
        self::assertIsArray($order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertSame(1, $order['lines'][0]['returnedQuantity']);
        $stored = $this->connection->fetchOne('SELECT return_lines FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsString($stored);
        self::assertSame([['quantity' => 1, 'variantId' => $variant]], json_decode($stored, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAReturnOfEveryPieceRefundsTheDeliveryToo(): void
    {
        [$orderId, $variant] = $this->shippedOrder(1_999);

        $order = $this->change($orderId, ['transition' => 'return', 'version' => 3, 'note' => 'Zwrot', 'lines' => [['variantId' => $variant, 'quantity' => 2]]], self::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['refund']);
        self::assertSame(24_600 + 1_999, $order['refund']['amount']);
    }

    public function testAReturnWithoutLinesReturnsTheWholeOrder(): void
    {
        [$orderId] = $this->shippedOrder();

        $order = $this->change($orderId, ['transition' => 'return', 'version' => 3, 'note' => 'Zwrot', 'lines' => null], self::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['refund']);
        self::assertSame(24_600, $order['refund']['amount']);
        self::assertIsArray($order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertSame(2, $order['lines'][0]['returnedQuantity']);
    }

    public function testAnOrderNotReturnedHasNoReturnedQuantities(): void
    {
        [$orderId] = $this->shippedOrder();

        $order = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertNull($order['lines'][0]['returnedQuantity']);
    }

    /**
     * @return iterable<string, array{mixed, string, string}> the lines (`VARIANT` for the variant of the order), the path and the message
     */
    public static function refusedReturnLines(): iterable
    {
        $other = '0192f0c4-7c1a-7c4e-9a6e-0000000000aa';
        yield 'more pieces than ordered' => [[['variantId' => 'VARIANT', 'quantity' => 3]], 'lines[0].quantity', 'Podaj liczbę sztuk od 0 do ilości z zamówienia.'];
        yield 'a variant of no line' => [[['variantId' => $other, 'quantity' => 1]], 'lines[0].variantId', 'Ten wariant nie należy do zamówienia.'];
        yield 'a variant twice' => [[['variantId' => 'VARIANT', 'quantity' => 1], ['variantId' => 'VARIANT', 'quantity' => 1]], 'lines[1].variantId', 'Wariant może wystąpić na liście tylko raz.'];
        yield 'no piece' => [[['variantId' => 'VARIANT', 'quantity' => 0]], 'lines', 'Zwróć co najmniej jedną sztukę.'];
        yield 'an empty list' => [[], 'lines', 'Zwróć co najmniej jedną sztukę.'];
        yield 'a negative quantity' => [[['variantId' => 'VARIANT', 'quantity' => -1]], 'lines[0].quantity', 'Liczba sztuk musi być liczbą całkowitą od 0 do 99.'];
        yield 'a quantity as a string' => [[['variantId' => 'VARIANT', 'quantity' => '1']], 'lines[0].quantity', 'Liczba sztuk musi być liczbą całkowitą od 0 do 99.'];
        yield 'a variant that is no UUID' => [[['variantId' => 'abc', 'quantity' => 1]], 'lines[0].variantId', 'Identyfikator wariantu musi być UUID.'];
        yield 'an element that is no object' => [[1], 'lines[0]', 'Pozycja musi być obiektem z wariantem i liczbą sztuk.'];
        yield 'an object instead of a list' => [['variantId' => 'VARIANT', 'quantity' => 1], 'lines', 'Lista pozycji musi być listą najwyżej 50 pozycji.'];
        yield 'a string' => ['all', 'lines', 'Lista pozycji musi być listą najwyżej 50 pozycji.'];
    }

    #[DataProvider('refusedReturnLines')]
    public function testRefusedReturnLinesAreA422AtTheirFieldAndChangeNothing(mixed $lines, string $path, string $message): void
    {
        [$orderId, $variant] = $this->shippedOrder();
        $lines = self::withVariant($lines, $variant);

        $problem = $this->change($orderId, ['transition' => 'return', 'version' => 3, 'note' => 'Zwrot', 'lines' => $lines], self::staff(['admin']));

        self::assertSame([$path], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame($message, $problem['violations'][0]['title'] ?? null);
        self::assertSame(['shipped', 3], $this->stored($orderId));
        self::assertNull($this->connection->fetchOne('SELECT return_lines FROM ordering_order WHERE id = ?', [$orderId]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transitionsWithoutLines(): iterable
    {
        yield 'deliver' => ['deliver', 'shipped'];
        yield 'ship' => ['ship', 'paid'];
        yield 'cancel' => ['cancel', 'paid'];
    }

    #[DataProvider('transitionsWithoutLines')]
    public function testOtherTransitionsTakeNoReturnLines(string $transition, string $before): void
    {
        [$orderId, $version] = $this->orderBefore($before);

        $problem = $this->change($orderId, ['transition' => $transition, 'version' => $version, 'note' => 'Notatka', 'lines' => []], self::staff(['admin']));

        self::assertSame(['lines'], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame('Pozycje zwrotu można podać tylko przy zwrocie.', $problem['violations'][0]['title'] ?? null);
        self::assertSame([$before, $version], $this->stored($orderId));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function forbiddenTransitions(): iterable
    {
        yield 'warehouse cancels' => [['warehouse'], 'cancel'];
        yield 'warehouse registers a return' => [['warehouse'], 'return'];
        yield 'support ships' => [['support'], 'ship'];
        yield 'support delivers' => [['support'], 'deliver'];
        foreach (['ship', 'deliver', 'cancel', 'return'] as $transition) {
            yield 'marketing '.$transition => [['marketing'], $transition];
            yield 'no staff role '.$transition => [[], $transition];
        }
        yield 'warehouse with marketing cancels' => [['warehouse', 'marketing'], 'cancel'];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('forbiddenTransitions')]
    public function testATransitionOfAnotherRoleIsForbiddenAndChangesNothing(array $roles, string $transition): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $this->assertProblem(403, $this->change($orderId, ['transition' => $transition, 'version' => 2, 'note' => 'Notatka'], self::staff($roles)));

        self::assertSame(['paid', 2], $this->stored($orderId));
        self::assertSame([5, 2], OrderingFixture::stock($this->connection, $variant));
    }

    public function testMarketingIsForbiddenBeforeTheBodyIsRead(): void
    {
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, '{not json', self::staff(['marketing'])));
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, ['transition' => 'fly'], self::staff(['marketing'])));
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, 'transition=ship', self::staff(['marketing']), 'text/plain'));
    }

    public function testTheBodyIsCheckedBeforeTheRoleOfTheTransition(): void
    {
        [$orderId] = $this->paidOrder();

        self::assertSame(['note'], $this->violationPaths(422, $this->change($orderId, ['transition' => 'cancel', 'version' => 2, 'note' => null], self::staff(['warehouse']))));
        self::assertSame(['version'], $this->violationPaths(422, $this->change($orderId, ['transition' => 'ship', 'version' => 'x', 'note' => null], self::staff(['support']))));
        $this->assertProblem(400, $this->change($orderId, '{"transition": "ship"', self::staff(['support'])));
        $this->assertProblem(415, $this->change($orderId, 'transition=ship', self::staff(['support']), 'text/plain'));
    }

    public function testTheRoleOfTheTransitionIsCheckedBeforeTheOrderIsLookedFor(): void
    {
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, ['transition' => 'ship', 'version' => 2, 'note' => null], self::staff(['support'])));
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, ['transition' => 'cancel', 'version' => 2, 'note' => 'Brak'], self::staff(['warehouse'])));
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

    public function testAnotherNotationOfTheOrderIdChangesTheSameOrder(): void
    {
        [$orderId] = $this->paidOrder();

        foreach (InputValues::equivalentUuidForms($orderId) as [$notation]) {
            $this->change($notation, ['transition' => 'ship', 'version' => 2, 'note' => null], self::staff(['warehouse']));

            self::assertResponseStatusCodeSame(200);
            self::assertSame(['shipped', 3], $this->stored($orderId));
        }
    }

    #[DataProvider('unknownOrders')]
    public function testAnUnknownOrderIsA404BeforeAnyConflict(string $orderId): void
    {
        $this->assertProblem(404, $this->change($orderId, ['transition' => 'deliver', 'version' => 99, 'note' => null], self::staff(['admin'])));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function transitionsOutsideTheTable(): iterable
    {
        yield 'deliver a paid order' => ['deliver', null];
        yield 'return a paid order' => ['return', 'Zwrot'];
    }

    #[DataProvider('transitionsOutsideTheTable')]
    public function testATransitionTheStatusDoesNotAllowIsAConflictAndChangesNothing(string $transition, ?string $note): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $this->assertConflict(self::CONFLICT_PREFIX.'order-transition-not-allowed', 'Tej zmiany nie można wykonać w obecnym statusie zamówienia.', $this->change($orderId, ['transition' => $transition, 'version' => 2, 'note' => $note], self::staff(['admin'])));

        self::assertSame(['paid', 2], $this->stored($orderId));
        self::assertSame([5, 2], OrderingFixture::stock($this->connection, $variant));
    }

    public function testSupportCancelsANewOrderWithANoteWithoutARefund(): void
    {
        [$orderId, $variant] = $this->newOrder();

        $order = $this->change($orderId, ['transition' => 'cancel', 'version' => 1, 'note' => 'Klient prosi o anulowanie'], self::staff(['support']));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['cancelled', 'staff', 2, [], false, null, null], [$order['status'], $order['cancellationReason'], $order['version'], $order['allowedTransitions'], $order['canCompleteRefund'], $order['refund'], $order['paidAt']]);
        self::assertSame([5, 0], OrderingFixture::stock($this->connection, $variant), 'the reservation is released');
        self::assertSame(['cancelled', 2], $this->stored($orderId));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function staleVersions(): iterable
    {
        yield 'older' => [1];
        yield 'newer' => [3];
    }

    #[DataProvider('staleVersions')]
    public function testAStaleVersionIsAConflictAndChangesNothing(int $version): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $this->assertConflict('about:blank', 'Zamówienie zostało w międzyczasie zmienione.', $this->change($orderId, ['transition' => 'ship', 'version' => $version, 'note' => null], self::staff(['admin'])));

        self::assertSame(['paid', 2], $this->stored($orderId));
        self::assertSame([5, 2], OrderingFixture::stock($this->connection, $variant));
    }

    public function testRepeatingASuccessfulChangeIsAConflict(): void
    {
        [$orderId] = $this->paidOrder();
        $body = ['transition' => 'ship', 'version' => 2, 'note' => null];
        $this->change($orderId, $body, self::staff(['warehouse']));
        self::assertResponseStatusCodeSame(200);

        $this->assertConflict('about:blank', 'Zamówienie zostało w międzyczasie zmienione.', $this->change($orderId, $body, self::staff(['warehouse'])));
        self::assertSame(['shipped', 3], $this->stored($orderId));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        $valid = ['transition' => 'ship', 'version' => 2, 'note' => null];

        yield 'no transition' => [['version' => 2, 'note' => null], 'transition'];
        yield 'no version' => [['transition' => 'ship', 'note' => null], 'version'];
        yield 'no note' => [['transition' => 'ship', 'version' => 2], 'note'];
        yield 'an unknown transition' => [['transition' => 'pay'] + $valid, 'transition'];
        yield 'a transition in upper case' => [['transition' => 'SHIP'] + $valid, 'transition'];
        yield 'a null transition' => [['transition' => null] + $valid, 'transition'];
        yield 'a transition that is no string' => [['transition' => 1] + $valid, 'transition'];
        yield 'a null version' => [['version' => null] + $valid, 'version'];
        yield 'version zero' => [['version' => 0] + $valid, 'version'];
        yield 'a negative version' => [['version' => -1] + $valid, 'version'];
        yield 'a version as a string' => [['version' => '2'] + $valid, 'version'];
        yield 'a fractional version' => [['version' => 2.5] + $valid, 'version'];
        yield 'a note that is no string' => [['note' => 12] + $valid, 'note'];
        yield 'a note over 500 characters' => [['note' => str_repeat('a', 501)] + $valid, 'note'];
        yield 'a note of two lines' => [['note' => "Kurier\nDPD"] + $valid, 'note'];
        yield 'a note with a control character' => [['note' => "Kurier\x07"] + $valid, 'note'];
        yield 'a note with U+0085' => [['note' => "Kurier\u{0085}DPD"] + $valid, 'note'];
        yield 'a note with U+2028' => [['note' => "Kurier\u{2028}DPD"] + $valid, 'note'];
        yield 'a note with a trailing U+2029' => [['note' => "Kurier DPD\u{2029}"] + $valid, 'note'];
        yield 'a cancellation with a note of U+2028' => [['transition' => 'cancel', 'note' => "\u{2028}"] + $valid, 'note'];
        yield 'a note over 500 characters once trimmed of non-breaking spaces' => [['note' => "\u{00A0}".str_repeat('a', 501)."\u{00A0}"] + $valid, 'note'];
        yield 'a cancellation with a note of non-breaking spaces' => [['transition' => 'cancel', 'note' => "\u{00A0}\u{00A0}"] + $valid, 'note'];
        yield 'a return with a note of Unicode white space' => [['transition' => 'return', 'note' => " \u{3000}\u{2003}"] + $valid, 'note'];
        yield 'a cancellation without a note' => [['transition' => 'cancel'] + $valid, 'note'];
        yield 'a cancellation with a blank note' => [['transition' => 'cancel', 'note' => '  '] + $valid, 'note'];
        yield 'a return without a note' => [['transition' => 'return'] + $valid, 'note'];
        $units = ['variantId' => self::UNKNOWN_ORDER, 'warehouseId' => self::MAIN, 'quantity' => 1];
        yield 'a shipment without a plan' => [['picking' => null] + $valid, 'picking'];
        yield 'a shipment with an empty plan' => [['picking' => []] + $valid, 'picking'];
        yield 'a plan that is an object' => [['picking' => ['a' => $units]] + $valid, 'picking'];
        yield 'a plan over 4950 elements' => [['picking' => array_fill(0, 4951, $units)] + $valid, 'picking'];
        yield 'an element that is no object' => [['picking' => [1]] + $valid, 'picking[0]'];
        yield 'an element that is a list' => [['picking' => [[self::UNKNOWN_ORDER, self::MAIN, 1]]] + $valid, 'picking[0]'];
        yield 'a variant that is no UUID' => [['picking' => [['variantId' => 'x'] + $units]] + $valid, 'picking[0].variantId'];
        yield 'no warehouse' => [['picking' => [array_diff_key($units, ['warehouseId' => 1])]] + $valid, 'picking[0].warehouseId'];
        yield 'a warehouse that is no string' => [['picking' => [['warehouseId' => 7] + $units]] + $valid, 'picking[0].warehouseId'];
        yield 'a quantity of 0' => [['picking' => [['quantity' => 0] + $units]] + $valid, 'picking[0].quantity'];
        yield 'a quantity above 99' => [['picking' => [['quantity' => 100] + $units]] + $valid, 'picking[0].quantity'];
        yield 'a quantity as a string' => [['picking' => [['quantity' => '1'] + $units]] + $valid, 'picking[0].quantity'];
        yield 'a variant and warehouse twice in another letter case' => [['picking' => [$units, ['warehouseId' => strtoupper(self::MAIN)] + $units]] + $valid, 'picking[1]'];
        yield 'a plan with a cancellation' => [['transition' => 'cancel', 'note' => 'Brak', 'picking' => [$units]] + $valid, 'picking'];
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedBodyKeys(): iterable
    {
        return self::omittedKeys(['transition', 'version', 'note', 'trackingNumber', 'picking', 'lines']);
    }

    /**
     * @param list<string> $omitted
     */
    #[DataProvider('omittedBodyKeys')]
    public function testAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->change($orderId, self::bodyWithout(['transition' => 'ship', 'version' => 2, 'note' => null, 'trackingNumber' => null, 'picking' => $this->pickingOf($orderId), 'lines' => null], $omitted), self::staff(['admin']), withDefaults: false);

        $this->assertProblem(422, $problem);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        self::assertSame(['paid', 2], $this->stored($orderId));
    }

    public function testACancellationWithoutANoteKeyIsRequiredAtTheNoteOnly(): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->change($orderId, ['transition' => 'cancel', 'version' => 2], self::staff(['admin']));

        $this->assertProblem(422, $problem);
        self::assertRequiredAt(['note'], $problem['violations'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsA422WithItsViolationAndChangesNothing(array $body, string $path): void
    {
        [$orderId] = $this->paidOrder();

        self::assertSame([$path], $this->violationPaths(422, $this->change($orderId, $body, self::staff(['admin']))));

        self::assertSame(['paid', 2], $this->stored($orderId));
    }

    /**
     * @return iterable<string, array{string, string}> the note and the message at `note`
     */
    public static function notesWithTheirMessages(): iterable
    {
        foreach (InputValues::blankUnicodeTexts() as $name => [$text]) {
            yield 'only '.$name => [$text, 'Notatka jest wymagana.'];
        }
        yield 'U+2028' => ["Brak\u{2028}kuriera", 'Notatka zawiera niedozwolone znaki.'];
        yield 'U+2029' => ["Brak\u{2029}kuriera", 'Notatka zawiera niedozwolone znaki.'];
        yield 'U+0085' => ["Brak\u{0085}kuriera", 'Notatka zawiera niedozwolone znaki.'];
        yield 'U+2028 alone' => ["\u{2028}", 'Notatka zawiera niedozwolone znaki.'];
        yield 'over 500 characters once trimmed' => ["\u{00A0}".str_repeat('ą', 501)."\u{00A0}", 'Notatka może mieć najwyżej 500 znaków.'];
    }

    #[DataProvider('notesWithTheirMessages')]
    public function testACancellationWithAnUnacceptableNoteGivesOneMessageAtTheNote(string $note, string $message): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->change($orderId, ['transition' => 'cancel', 'version' => 2, 'note' => $note], self::staff(['support']));

        self::assertSame(['note'], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertCount(1, $problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame($message, $problem['violations'][0]['title'] ?? null);
        self::assertSame(['paid', 2], $this->stored($orderId));
    }

    public function testANoteOfNonBreakingSpacesIsNoNoteForAShipment(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => "\u{00A0}\u{00A0}"], self::staff(['warehouse']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['history']);
        self::assertNull(((array) end($order['history']))['note']);
    }

    public function testANoteIsTrimmedOfNonBreakingSpaces(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'cancel', 'version' => 2, 'note' => "\u{00A0}Klient zrezygnował\u{00A0}"], self::staff(['support']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['history']);
        self::assertSame('Klient zrezygnował', ((array) end($order['history']))['note']);
    }

    public function testTheLongestNoteIsAccepted(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'cancel', 'version' => 2, 'note' => ' '.str_repeat('ą', 500).' '], self::staff(['support']));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['history']);
        self::assertSame(str_repeat('ą', 500), ((array) end($order['history']))['note']);
    }

    public function testAShipmentWithANumberKeepsItAndTheViewHasTheShipmentWithTheLink(): void
    {
        [$orderId] = $this->paidOrder();
        $this->connection->executeStatement("UPDATE ordering_order SET delivery_tracking_url_template = 'https://tracking.example.com/{numer}' WHERE id = ?", [$orderId]);

        $order = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => null, 'trackingNumber' => " JJD0002-4455\u{00A0}"], self::staff(['warehouse']));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['carrier' => 'Kurier testowy bez kosztu', 'trackingNumber' => 'JJD0002-4455', 'trackingUrl' => 'https://tracking.example.com/JJD0002-4455'], $order['shipment']);
        self::assertSame(['methodName' => 'Kurier testowy bez kosztu', 'gross' => 0], $order['delivery']);
        self::assertSame('JJD0002-4455', $this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testAShipmentWithoutANumberHasNoShipmentButKeepsTheDelivery(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => null, 'trackingNumber' => null], self::staff(['warehouse']));

        self::assertResponseStatusCodeSame(200);
        self::assertNull($order['shipment']);
        self::assertSame(['methodName' => 'Kurier testowy bez kosztu', 'gross' => 0], $order['delivery']);
        self::assertNull($this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$orderId]) ?: null);
    }

    /**
     * @return iterable<string, array{string, string}> the transition and its status before it
     */
    public static function everyTransition(): iterable
    {
        yield 'ship' => ['ship', 'paid'];
        yield 'deliver' => ['deliver', 'shipped'];
        yield 'cancel' => ['cancel', 'paid'];
        yield 'return' => ['return', 'shipped'];
    }

    /**
     * @return iterable<string, array{string|null, string, string}> the blank text, the transition and its status before it
     */
    public static function blankNumbersAtEveryTransition(): iterable
    {
        $blank = ['null' => null, 'empty' => '', 'spaces' => '   '];
        foreach (InputValues::blankUnicodeTexts() as $name => [$text]) {
            $blank['only '.$name] = $text;
        }
        foreach ($blank as $name => $text) {
            foreach (self::everyTransition() as $transition => [$value, $before]) {
                yield $name.', '.$transition => [$text, $value, $before];
            }
        }
    }

    #[DataProvider('blankNumbersAtEveryTransition')]
    public function testNullAndNothingButWhiteSpaceAreNoNumberAtEveryTransition(?string $number, string $transition, string $before): void
    {
        [$orderId, $version] = $this->orderBefore($before);

        $order = $this->change($orderId, ['transition' => $transition, 'version' => $version, 'note' => \in_array($transition, ['cancel', 'return'], true) ? 'Notatka' : null, 'trackingNumber' => $number], self::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertNull($order['shipment']);
        self::assertNull($this->connection->fetchOne('SELECT tracking_number FROM ordering_order WHERE id = ?', [$orderId]) ?: null);
    }

    /**
     * @return iterable<string, array{mixed, string}> the value of a shipment and the message at `trackingNumber`
     */
    public static function refusedForAShipment(): iterable
    {
        $format = 'Numer przesyłki może mieć 1–40 znaków: litery bez polskich znaków, cyfry i myślniki.';
        yield 'a Polish letter' => ['PRZESYŁKA-1', $format];
        yield 'a space inside' => ['123 456', $format];
        yield '41 characters' => [str_repeat('a', 41), $format];
        yield 'a NUL' => ["123\0456", $format];
        yield 'U+2028 inside' => ["123\u{2028}456", $format];
        yield 'a NBSP inside' => ["123\u{00A0}456", $format];
        yield 'a number' => [123, 'Numer przesyłki musi być tekstem.'];
        yield 'false' => [false, 'Numer przesyłki musi być tekstem.'];
        yield 'a list' => [[], 'Numer przesyłki musi być tekstem.'];
    }

    #[DataProvider('refusedForAShipment')]
    public function testAShipmentRefusesANumberOfAWrongShapeOrTypeAtTheFieldAndChangesNothing(mixed $value, string $message): void
    {
        [$orderId, $variant] = $this->paidOrder();

        $problem = $this->change($orderId, ['transition' => 'ship', 'version' => 2, 'note' => null, 'trackingNumber' => $value], self::staff(['warehouse']));

        self::assertSame(['trackingNumber'], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertCount(1, $problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame($message, $problem['violations'][0]['title'] ?? null);
        self::assertSame(['paid', 2], $this->stored($orderId));
        self::assertSame([5, 2], OrderingFixture::stock($this->connection, $variant), 'the reservation stays');
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function numbersOfOtherTransitions(): iterable
    {
        $values = ['a good number' => 'JJD-1', 'a bad format' => 'PRZESYŁKA 1', 'too long' => str_repeat('a', 41), 'a NUL' => "1\0", 'a number' => 123, 'true' => true, 'false' => false, 'zero' => 0, 'a list' => []];
        foreach (self::everyTransition() as $transition => [$value, $before]) {
            if ('ship' === $value) {
                continue;
            }
            foreach ($values as $name => $number) {
                yield $name.', '.$transition => [$value, $before, $number];
            }
        }
    }

    #[DataProvider('numbersOfOtherTransitions')]
    public function testOtherTransitionsTakeNoNumberOfAnyShapeAndChangeNothing(string $transition, string $before, mixed $number): void
    {
        [$orderId, $version] = $this->orderBefore($before);

        $problem = $this->change($orderId, ['transition' => $transition, 'version' => $version, 'note' => 'deliver' === $transition ? null : 'Notatka', 'trackingNumber' => $number], self::staff(['admin']));

        self::assertSame(['trackingNumber'], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertCount(1, $problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame('Numer przesyłki można podać tylko przy wysyłce.', $problem['violations'][0]['title'] ?? null, 'before the message of the format');
        self::assertSame([$before, $version], $this->stored($orderId));
    }

    /**
     * An order of a guest in the status before a transition (paid: version 2; shipped: version 3).
     *
     * @return array{string, int} the order and its version
     */
    private function orderBefore(string $status): array
    {
        [$orderId] = $this->paidOrder();
        if ('shipped' === $status) {
            $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
            $this->entityManager->clear();
        }

        return [$orderId, 'shipped' === $status ? 3 : 2];
    }

    /**
     * A shipped order of a guest (version 3): one line of 2 pieces of 12 300 and a delivery of the given cost.
     *
     * @return array{string, string} the order and its variant
     */
    private function shippedOrder(int $deliveryGross = 0): array
    {
        [$orderId, $variant] = $this->paidOrder(deliveryGross: $deliveryGross);
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->entityManager->clear();

        return [$orderId, $variant];
    }

    private static function withVariant(mixed $lines, string $variant): mixed
    {
        if (!\is_array($lines)) {
            return $lines;
        }

        return array_map(static fn (mixed $value): mixed => 'VARIANT' === $value ? $variant : (\is_array($value) ? self::withVariant($value, $variant) : $value), $lines);
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        [$orderId] = $this->paidOrder();
        $body = ['transition' => 'ship', 'version' => 2, 'note' => null];

        $this->assertUnauthorized($this->change($orderId, $body, null));
        $this->assertUnauthorized($this->change($orderId, $body, TestTokenFactory::customer()));
        self::assertSame(['paid', 2], $this->stored($orderId));
    }

    /**
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function change(string $orderId, array|string $body, ?string $token, string $contentType = 'application/json', bool $withDefaults = true): array
    {
        // The keys are required (W8, R6, F8): the bodies of the tests that are not about them say "no number", send the
        // picking plan of the order with a shipment, like the panel, and "the whole order" unless they set them.
        if ($withDefaults && \is_array($body)) {
            $body += ['trackingNumber' => null, 'picking' => 'ship' === ($body['transition'] ?? null) ? $this->pickingOf($orderId) : null, 'lines' => null];
        }

        return $this->postJson('/api/v1/admin/orders/'.$orderId.'/status-changes', $body, $token, $contentType);
    }

    /**
     * @return list<array{variantId: string, warehouseId: string, quantity: int}> the picking plan of the order as the
     *                                                                            panel sends it; for an order without an
     *                                                                            active reservation a well-formed plan
     *                                                                            of an unknown variant
     */
    private function pickingOf(string $orderId): array
    {
        try {
            return PickingPlans::body(self::getContainer(), strtolower($orderId));
        } catch (PickingPlanNotFound) {
            return [['variantId' => self::UNKNOWN_ORDER, 'warehouseId' => self::MAIN, 'quantity' => 1]];
        }
    }

    private function secondWarehouseWith(string $variant, int $units): string
    {
        $this->connection->executeStatement("INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, 'T-KRK', 'Kraków', 2, 1)", [self::SECOND]);
        $this->connection->executeStatement('UPDATE inventory_warehouse_stock SET physical = physical - ? WHERE variant_id = ? AND warehouse_id = ?', [$units, $variant, self::MAIN]);
        $this->connection->executeStatement('INSERT INTO inventory_warehouse_stock (variant_id, warehouse_id, physical) VALUES (?, ?, ?)', [$variant, self::SECOND, $units]);

        return self::SECOND;
    }

    /**
     * @return array<string, int> the units of the variant by warehouse
     */
    private function warehouseUnits(string $variant): array
    {
        /** @var array<string, int> */
        return $this->connection->fetchAllKeyValue('SELECT warehouse_id, physical FROM inventory_warehouse_stock WHERE variant_id = ? ORDER BY warehouse_id', [$variant]);
    }

    /**
     * @return list<mixed> the status and the version of the stored order
     */
    private function stored(string $orderId): array
    {
        $row = $this->connection->fetchNumeric('SELECT status, version FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsArray($row);

        return $row;
    }
}
