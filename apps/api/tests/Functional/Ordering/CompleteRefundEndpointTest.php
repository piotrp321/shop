<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/v1/admin/orders/{orderId}/refund-completion on PostgreSQL (shop_test, rolled back after each test): the
 * completion of a pending refund, the rule of the roles of the voter before the body, then 404 and 409.
 */
final class CompleteRefundEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;
    use RequiredKeyViolationsTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';
    private const string CONFLICT_PREFIX = 'tag:piotrp321.github.io,2026:shop/problems/';

    public function testSupportCompletesThePendingRefund(): void
    {
        $orderId = $this->cancelledOrder();

        $order = $this->complete($orderId, ['version' => 3, 'note' => ' Przelew wysłany '], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], 'bartek'));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['cancelled', 4, false], [$order['status'], $order['version'], $order['canCompleteRefund']]);
        self::assertIsArray($order['refund']);
        self::assertSame([TestTokenFactory::STAFF_ID, 'bartek', 'Przelew wysłany', false], [$order['refund']['completedByStaffId'], $order['refund']['completedByUsername'], $order['refund']['note'], $order['refund']['overdue']]);
        self::assertUtc($order['refund']['completedAt']);
        self::assertSame([4, 'bartek'], $this->connection->fetchNumeric('SELECT version, refund_completed_by_username FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testAnAdministratorCompletesItWithoutANote(): void
    {
        $orderId = $this->cancelledOrder();

        $order = $this->complete($orderId, ['version' => 3, 'note' => null], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['refund']);
        self::assertNull($order['refund']['note']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function nonRefunders(): iterable
    {
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('nonRefunders')]
    public function testOnlyAdminAndSupportCompleteRefundsAndTheRoleIsCheckedFirst(array $roles): void
    {
        $orderId = $this->cancelledOrder();

        $this->assertProblem(403, $this->complete($orderId, ['version' => 3, 'note' => null], self::staff($roles)));
        $this->assertProblem(403, $this->complete($orderId, '{not json', self::staff($roles)));
        $this->assertProblem(403, $this->complete($orderId, ['version' => 'x'], self::staff($roles)));
        $this->assertProblem(403, $this->complete($orderId, 'version=3', self::staff($roles), 'text/plain'));
        $this->assertProblem(403, $this->complete(self::UNKNOWN_ORDER, ['version' => 3, 'note' => null], self::staff($roles)));

        self::assertSame([3, null], $this->connection->fetchNumeric('SELECT version, refund_completed_at FROM ordering_order WHERE id = ?', [$orderId]));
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

    public function testAnotherNotationOfTheOrderIdCompletesTheRefundOfTheSameOrder(): void
    {
        $orderId = $this->cancelledOrder();

        foreach (InputValues::equivalentUuidForms($orderId) as [$notation]) {
            $order = $this->complete($notation, ['version' => 3, 'note' => null], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

            self::assertResponseStatusCodeSame(200);
            self::assertIsArray($order['refund']);
            self::assertSame($orderId, $order['orderId']);
        }
    }

    #[DataProvider('unknownOrders')]
    public function testAnUnknownOrderIsA404BeforeAnyConflict(string $orderId): void
    {
        $this->assertProblem(404, $this->complete($orderId, ['version' => 99, 'note' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
    }

    public function testTheRefundOfAReturnIsCompletedOnItsOwnAndOnlyOnce(): void
    {
        [$orderId, $returnId] = $this->returnedOrder();

        $order = $this->complete($orderId, ['returnId' => strtoupper($returnId), 'version' => 5, 'note' => 'Przelew zwrotu'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], 'bartek'));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame([6, false, null], [$order['version'], $order['canCompleteRefund'], $order['refund']]);
        self::assertIsArray($order['returns']);
        $return = $order['returns'][0];
        self::assertIsArray($return);
        $refund = $return['refund'];
        self::assertIsArray($refund);
        self::assertSame([TestTokenFactory::STAFF_ID, 'bartek', 'Przelew zwrotu'], [$refund['completedByStaffId'], $refund['completedByUsername'], $refund['note']]);
        $this->assertConflict(self::CONFLICT_PREFIX.'refund-not-pending', 'To zamówienie nie ma zwrotu do wykonania.', $this->complete($orderId, ['returnId' => $returnId, 'version' => 6, 'note' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        self::assertSame([null], $this->connection->fetchFirstColumn('SELECT pending_refund_amount FROM ordering_order WHERE id = ?', [$orderId]), 'a completed refund leaves the summary of the pending ones');
    }

    public function testTheRefundOfTheCancellationIsNotTheOneOfAReturnAndAnUnknownReturnIsAConflict(): void
    {
        [$orderId] = $this->returnedOrder();

        $this->assertConflict(self::CONFLICT_PREFIX.'refund-not-pending', 'To zamówienie nie ma zwrotu do wykonania.', $this->complete($orderId, ['returnId' => null, 'version' => 5, 'note' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        $this->assertConflict(self::CONFLICT_PREFIX.'refund-not-pending', 'To zamówienie nie ma zwrotu do wykonania.', $this->complete($orderId, ['returnId' => '0192f0c4-7c1a-7c4e-9a6e-0000000000cc', 'version' => 5, 'note' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        self::assertSame([5], $this->connection->fetchFirstColumn('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testAnOrderWithoutARefundIsAConflict(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertConflict(self::CONFLICT_PREFIX.'refund-not-pending', 'To zamówienie nie ma zwrotu do wykonania.', $this->complete($orderId, ['version' => 2, 'note' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        self::assertSame([2], $this->connection->fetchFirstColumn('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testAStaleVersionIsAConflictAndChangesNothing(): void
    {
        $orderId = $this->cancelledOrder();

        $this->assertConflict('about:blank', 'Zamówienie zostało w międzyczasie zmienione.', $this->complete($orderId, ['version' => 2, 'note' => null], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        self::assertSame([3, null], $this->connection->fetchNumeric('SELECT version, refund_completed_at FROM ordering_order WHERE id = ?', [$orderId]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'a return id that is no UUID' => [['returnId' => 'R-1', 'version' => 3, 'note' => null], 'returnId'];
        yield 'a return id that is no text' => [['returnId' => 1, 'version' => 3, 'note' => null], 'returnId'];
        yield 'a null version' => [['version' => null, 'note' => null], 'version'];
        yield 'version zero' => [['version' => 0, 'note' => null], 'version'];
        yield 'a version as a string' => [['version' => '3', 'note' => null], 'version'];
        yield 'a note over 500 characters' => [['version' => 3, 'note' => str_repeat('a', 501)], 'note'];
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedBodyKeys(): iterable
    {
        return self::omittedKeys(['returnId', 'version', 'note']);
    }

    /**
     * @param list<string> $omitted
     */
    #[DataProvider('omittedBodyKeys')]
    public function testAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        $orderId = $this->cancelledOrder();

        $problem = $this->postJson('/api/v1/admin/orders/'.$orderId.'/refund-completion', self::bodyWithout(['returnId' => null, 'version' => 3, 'note' => null], $omitted), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        $this->assertProblem(422, $problem);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        self::assertSame([3, null], $this->connection->fetchNumeric('SELECT version, refund_completed_at FROM ordering_order WHERE id = ?', [$orderId]));
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsA422WithItsViolation(array $body, string $path): void
    {
        $orderId = $this->cancelledOrder();

        self::assertSame([$path], $this->violationPaths(422, $this->complete($orderId, $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        self::assertSame([3, null], $this->connection->fetchNumeric('SELECT version, refund_completed_at FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testABodyThatIsNoJsonIsA400AndAnotherMediaTypeA415(): void
    {
        $orderId = $this->cancelledOrder();

        $this->assertProblem(400, $this->complete($orderId, '{"version": 3', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        $this->assertProblem(415, $this->complete($orderId, 'version=3', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]), 'text/plain'));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        $orderId = $this->cancelledOrder();

        $this->assertUnauthorized($this->complete($orderId, ['version' => 3, 'note' => null], null));
        $this->assertUnauthorized($this->complete($orderId, ['version' => 3, 'note' => null], TestTokenFactory::customer()));
    }

    /**
     * A paid order cancelled by staff: version 3, a pending refund.
     */
    private function cancelledOrder(): string
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Cancel, 2, 'Brak towaru', 'kc-staff-1', 'anna'));
        $this->entityManager->clear();

        return $orderId;
    }

    /**
     * A paid order shipped, delivered and returned by staff: version 5, a pending refund of the return.
     *
     * @return array{string, string} the id of the order and of its return
     */
    private function returnedOrder(): array
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'anna'));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 4, 'Paczka wróciła', 'kc-staff-1', 'anna'));
        $this->entityManager->clear();
        $returnId = $this->connection->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]);
        \assert(\is_string($returnId));

        return [$orderId, $returnId];
    }

    /**
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function complete(string $orderId, array|string $body, ?string $token, string $contentType = 'application/json'): array
    {
        // The refund of the cancellation (no return), unless the body names a return.
        if (\is_array($body) && !\array_key_exists('returnId', $body)) {
            $body = ['returnId' => null] + $body;
        }

        return $this->postJson('/api/v1/admin/orders/'.$orderId.'/refund-completion', $body, $token, $contentType);
    }
}
