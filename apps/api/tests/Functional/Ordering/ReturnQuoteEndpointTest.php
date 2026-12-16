<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Support\PickingPlans;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/v1/admin/orders/{orderId}/return-quote on PostgreSQL (shop_test, rolled back after each test): the refund
 * a return of the given pieces would make (F8 of docs/features/invoicing/spec.md), counted by the order as the return
 * counts it, for the staff members who register returns; nothing is changed.
 */
final class ReturnQuoteEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;
    use RequiredKeyViolationsTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';

    public function testTheQuoteOfSomePiecesLeavesTheDeliveryOutAndChangesNothing(): void
    {
        [$orderId, $variant] = $this->shippedOrder(1_999);

        $quote = $this->quote($orderId, ['lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('ReturnQuote', $quote);
        $before = new \DateTimeImmutable('+14 days -1 minute');
        self::assertSame([12_300, 'PLN', true], [$quote['amount'], $quote['currency'], $quote['customerNotified']]);
        self::assertUtc($quote['dueAt']);
        \assert(\is_string($quote['dueAt']));
        $dueAt = new \DateTimeImmutable($quote['dueAt']);
        self::assertTrue($dueAt > $before && $dueAt < new \DateTimeImmutable('+14 days +1 minute'), 'the refund is due 14 days from now');
        self::assertSame(['delivered', 4], $this->connection->fetchNumeric('SELECT status, version FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testTheQuoteOfEveryPieceOrOfNoLinesHasTheDelivery(): void
    {
        [$orderId, $variant] = $this->shippedOrder(1_999);

        foreach ([[['variantId' => $variant, 'quantity' => 2]], null] as $lines) {
            $quote = $this->quote($orderId, ['lines' => $lines], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
            self::assertSame([24_600 + 1_999, 'PLN'], [$quote['amount'], $quote['currency']]);
        }
    }

    public function testRefusedLinesAreA422AtTheirField(): void
    {
        [$orderId, $variant] = $this->shippedOrder();

        self::assertSame(['lines[0].quantity'], $this->violationPaths(422, $this->quote($orderId, ['lines' => [['variantId' => $variant, 'quantity' => 3]]], self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        self::assertSame(['lines'], $this->violationPaths(422, $this->quote($orderId, ['lines' => [['variantId' => $variant, 'quantity' => 0]]], self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        self::assertSame(['lines[0].variantId'], $this->violationPaths(422, $this->quote($orderId, ['lines' => [['variantId' => 'abc', 'quantity' => 1]]], self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        self::assertRequiredAt(['lines'], $this->quote($orderId, [], self::staff([DefaultStaffRoles::ADMINISTRATOR]))['violations'] ?? null);
    }

    public function testOnlyTheStaffWhoRegisterReturnsGetAQuote(): void
    {
        [$orderId] = $this->shippedOrder();

        $this->assertProblem(403, $this->quote($orderId, ['lines' => null], self::staff([DefaultStaffRoles::WAREHOUSE])));
        $this->assertProblem(403, $this->quote($orderId, ['lines' => null], self::staff([DefaultStaffRoles::MARKETING])));
        $this->assertUnauthorized($this->quote($orderId, ['lines' => null], null));
    }

    public function testAnUnknownOrderIsA404(): void
    {
        $this->assertProblem(404, $this->quote(self::UNKNOWN_ORDER, ['lines' => null], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function ordersNotToReturn(): iterable
    {
        yield 'paid' => [false];
        yield 'returned' => [true];
    }

    #[DataProvider('ordersNotToReturn')]
    public function testAnOrderWhoseStatusAllowsNoReturnIsAConflict(bool $returned): void
    {
        [$orderId] = $returned ? $this->shippedOrder() : $this->paidOrder();
        if ($returned) {
            $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 4, 'Zwrot', 'kc-staff-1', 'anna'));
            $this->entityManager->clear();
        }

        $this->assertConflict('tag:piotrp321.github.io,2026:shop/problems/order-transition-not-allowed', 'Tej zmiany nie można wykonać w obecnym statusie zamówienia.', $this->quote($orderId, ['lines' => null], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    /**
     * A delivered order of a guest (version 4): one line of 2 pieces of 12 300 and a delivery of the given cost.
     *
     * @return array{string, string} the order and its variant
     */
    private function shippedOrder(int $deliveryGross = 0): array
    {
        [$orderId, $variant] = $this->paidOrder(deliveryGross: $deliveryGross);
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'marek'));
        $this->entityManager->clear();

        return [$orderId, $variant];
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function quote(string $orderId, array $body, ?string $token): array
    {
        return $this->postJson('/api/v1/admin/orders/'.$orderId.'/return-quote', $body, $token);
    }
}
