<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/admin/orders/{orderId} on PostgreSQL (shop_test, rolled back after each test).
 */
final class GetBackofficeOrderEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';

    public function testThePaidOrderWithItsContactAddressLinesTotalsPaymentHistoryAndVersion(): void
    {
        [$orderId, $variant] = $this->paidOrder('Jan.Kowalski@Example.com');
        $paymentId = $this->connection->fetchOne('SELECT payment_id FROM ordering_order WHERE id = ?', [$orderId]);

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame([$orderId, 'paid', 2], [$order['orderId'], $order['status'], $order['version']]);
        self::assertIsString($order['number']);
        self::assertMatchesRegularExpression('/^R-[1-9][0-9]{5,}$/D', $order['number']);
        self::assertSame(['Jan.Kowalski@Example.com', 'Jan Kowalski', '+48600100200'], [$order['email'], $order['fullName'], $order['phone']]);
        self::assertSame(['street' => 'Długa 1', 'postalCode' => '00-950', 'city' => 'Warszawa', 'country' => 'PL'], $order['shippingAddress']);
        self::assertIsArray($order['lines']);
        self::assertCount(1, $order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertSame([$variant, 2, 12_300, 24_600], [$order['lines'][0]['variantId'], $order['lines'][0]['quantity'], $order['lines'][0]['unitGross'], $order['lines'][0]['lineGross']]);
        self::assertSame(['net' => 20_000, 'vat' => 4_600, 'gross' => 24_600, 'currency' => 'PLN'], $order['totals']);
        foreach (['placedAt', 'paymentDeadline', 'paidAt'] as $moment) {
            self::assertUtc($order[$moment]);
        }
        self::assertSame($paymentId, $order['paymentId']);
        self::assertSame([null, null, null, null, null], [$order['shippedAt'], $order['deliveredAt'], $order['cancelledAt'], $order['cancellationReason'], $order['returnedAt']]);
        self::assertIsArray($order['history']);
        self::assertSame(
            [[null, 'new', 'customer', null, null, null], ['new', 'paid', 'system', null, null, null]],
            array_map(static fn (mixed $change): array => \is_array($change) ? [$change['from'], $change['to'], $change['actorType'], $change['staffId'], $change['staffUsername'], $change['note']] : [], $order['history']),
            'oldest first',
        );
        self::assertNull($order['refund']);
        self::assertSame(['ship', 'cancel'], $order['allowedTransitions']);
        self::assertFalse($order['canCompleteRefund']);
        self::assertNull($order['customerId'], 'a guest is no customer');
    }

    public function testAnOrderOfACustomerHasItsCustomerId(): void
    {
        $orderId = OrderingFixture::order($this->connection, customerId: 'kc-anna');

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame('kc-anna', $order['customerId']);
    }

    public function testAnOrderWithADeliveryHasItsMethodAndCostAndOneWithoutHasNone(): void
    {
        $withDelivery = OrderingFixture::order($this->connection, deliveryGross: 1_999);
        $without = OrderingFixture::order($this->connection);

        $order = $this->getJson($this->path($withDelivery), self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame(['methodName' => 'Kurier testowy', 'gross' => 1_999], $order['delivery']);
        self::assertSame(['net' => 1_000 + 1_625, 'vat' => 230 + 374, 'gross' => 1_230 + 1_999, 'currency' => 'PLN'], $order['totals']);

        $order = $this->getJson($this->path($without), self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertArrayHasKey('delivery', $order);
        self::assertNull($order['delivery']);
    }

    /**
     * Other details for the invoice (docs/features/invoicing/spec.md, F1): the stored details with the country, and
     * null for an order whose invoice goes to the buyer.
     */
    public function testAnOrderWithBillingDetailsHasThemAndOneWithoutHasNone(): void
    {
        $withBilling = OrderingFixture::order($this->connection);
        $without = OrderingFixture::order($this->connection);
        $billing = ['type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '5260250274', 'street' => 'ul. Długa 1', 'postalCode' => '00-950', 'city' => 'Kraków'];
        $this->connection->executeStatement('UPDATE ordering_order SET billing_details = ? WHERE id = ?', [json_encode($billing, \JSON_THROW_ON_ERROR), $withBilling]);

        $order = $this->getJson($this->path($withBilling), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame($billing + ['country' => 'PL'], $order['billingDetails']);

        $order = $this->getJson($this->path($without), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertArrayHasKey('billingDetails', $order);
        self::assertNull($order['billingDetails']);
    }

    public function testAnIdInUpperCaseIsTheSameOrder(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->getJson($this->path(strtoupper($orderId)), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($orderId, $order['orderId']);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function rolesAndTransitions(): iterable
    {
        yield 'admin' => [[DefaultStaffRoles::ADMINISTRATOR], ['ship', 'cancel'], ['deliver', 'return']];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE], ['ship'], ['deliver']];
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE], ['cancel'], ['return']];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $whenPaid
     * @param list<string> $whenShipped
     */
    #[DataProvider('rolesAndTransitions')]
    public function testTheAllowedTransitionsAreTheOnesOfTheStatusTheStaffMemberMayMake(array $roles, array $whenPaid, array $whenShipped): void
    {
        [$orderId] = $this->paidOrder();
        self::assertSame($whenPaid, $this->getJson($this->path($orderId), self::staff($roles))['allowedTransitions']);

        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));

        self::assertSame($whenShipped, $this->getJson($this->path($orderId), self::staff($roles))['allowedTransitions']);
    }

    public function testTheEffectsOfEveryAllowedTransitionComeFromTheRulesOfTheOrder(): void
    {
        [$orderId] = $this->paidOrder();

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame('paid', $order['paymentState']);
        self::assertIsArray($order['transitionEffects']);
        self::assertSame(['ship', 'cancel'], array_column($order['transitionEffects'], 'transition'));
        [$ship, $cancel] = $order['transitionEffects'];
        self::assertIsArray($ship);
        self::assertIsArray($cancel);
        self::assertSame(['transition' => 'ship', 'refund' => null, 'customerNotified' => true, 'stockReleased' => false, 'invoiceIssued' => true, 'invoiceCorrected' => false], $ship);
        self::assertSame([true, true, false, false], [$cancel['customerNotified'], $cancel['stockReleased'], $cancel['invoiceIssued'], $cancel['invoiceCorrected']]);
        self::assertIsArray($cancel['refund']);
        self::assertSame([24_600, 'PLN'], [$cancel['refund']['amount'], $cancel['refund']['currency']], 'the whole gross of a paid order');
        self::assertUtc($cancel['refund']['dueAt']);
        \assert(\is_string($cancel['refund']['dueAt']));
        $dueAt = new \DateTimeImmutable($cancel['refund']['dueAt']);
        self::assertTrue($dueAt > new \DateTimeImmutable('+14 days -1 minute') && $dueAt < new \DateTimeImmutable('+14 days +1 minute'));

        $support = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($support['transitionEffects']);
        self::assertSame(['cancel'], array_column($support['transitionEffects'], 'transition'), 'only the transitions the staff member may make');

        // A return of a shipped order gets a correction of its invoice (CorrectInvoiceOnReturn); its refund is quoted.
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
        $shipped = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsArray($shipped['transitionEffects']);
        self::assertSame(
            [['transition' => 'deliver', 'refund' => null, 'customerNotified' => false, 'stockReleased' => false, 'invoiceIssued' => false, 'invoiceCorrected' => false], ['transition' => 'return', 'refund' => null, 'customerNotified' => true, 'stockReleased' => false, 'invoiceIssued' => false, 'invoiceCorrected' => true]],
            $shipped['transitionEffects'],
        );
    }

    public function testAnUnpaidOrderIsCancelledWithoutARefund(): void
    {
        [$orderId] = $this->newOrder();

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame('awaiting', $order['paymentState']);
        self::assertSame([['transition' => 'cancel', 'refund' => null, 'customerNotified' => true, 'stockReleased' => true, 'invoiceIssued' => false, 'invoiceCorrected' => false]], $order['transitionEffects']);
    }

    public function testALineHasItsProductItsSkuAndTheImageOfTheCurrentCatalogAndNoImageOnceTheProductIsGone(): void
    {
        [$orderId, $variant] = $this->paidOrder();
        $productId = $this->connection->fetchOne('SELECT product_id FROM catalog_product_variant WHERE id = ?', [$variant]);
        $this->connection->executeStatement('UPDATE ordering_order_line SET sku = ? WHERE order_id = ?', ['KUB-001', $orderId]);
        $this->connection->executeStatement("UPDATE catalog_product SET images = '[{\"key\": \"originals/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg\", \"alt\": \"Kubek z przodu\"}]' WHERE id = ?", [$productId]);

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['lines']);
        $line = $order['lines'][0];
        self::assertIsArray($line);
        self::assertSame([$productId, 'KUB-001'], [$line['productId'], $line['sku']]);
        self::assertIsArray($line['image']);
        self::assertSame('Kubek z przodu', $line['image']['alt']);
        self::assertNotEmpty($line['image']['variants']);

        $this->connection->executeStatement('DELETE FROM catalog_product_variant WHERE id = ?', [$variant]);
        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertSame([$productId, 'KUB-001', null], [$order['lines'][0]['productId'], $order['lines'][0]['sku'], $order['lines'][0]['image']]);
    }

    public function testThePendingRefundWithItsDueDateOverdueAndWhoMayCompleteIt(): void
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Cancel, 2, 'Klient zrezygnował', 'kc-staff-1', 'anna'));

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertSame(['cancelled', 'staff', 3, []], [$order['status'], $order['cancellationReason'], $order['version'], $order['allowedTransitions']]);
        self::assertUtc($order['cancelledAt']);
        self::assertIsArray($order['refund']);
        self::assertMatchesSchema('BackofficeOrderRefund', $order['refund']);
        self::assertSame([24_600, 'PLN', false, null, null, null, null], [$order['refund']['amount'], $order['refund']['currency'], $order['refund']['overdue'], $order['refund']['completedAt'], $order['refund']['completedByStaffId'], $order['refund']['completedByUsername'], $order['refund']['note']]);
        self::assertUtc($order['refund']['dueAt']);
        self::assertIsString($order['cancelledAt']);
        self::assertIsString($order['refund']['dueAt']);
        self::assertSame(14 * 86_400, new \DateTimeImmutable($order['refund']['dueAt'])->getTimestamp() - new \DateTimeImmutable($order['cancelledAt'])->getTimestamp());
        self::assertIsArray($order['history']);
        self::assertSame(['paid', 'cancelled', 'staff', 'kc-staff-1', 'anna', 'Klient zrezygnował'], array_values(array_intersect_key((array) end($order['history']), array_flip(['from', 'to', 'actorType', 'staffId', 'staffUsername', 'note']))));
        self::assertTrue($order['canCompleteRefund']);
        self::assertTrue($this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]))['canCompleteRefund']);
        self::assertFalse($this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::WAREHOUSE]))['canCompleteRefund']);

        $this->connection->executeStatement("UPDATE ordering_order SET refund_due_at = now() - interval '1 minute' WHERE id = ?", [$orderId]);

        $overdue = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['refund'];
        self::assertIsArray($overdue);
        self::assertTrue($overdue['overdue']);
    }

    public function testACompletedRefundShowsItsCompletionAndCanNoLongerBeCompleted(): void
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Return, 3, 'Paczka wróciła', 'kc-staff-1', 'anna'));
        $returnId = $this->connection->fetchOne('SELECT id FROM ordering_order_return WHERE order_id = ?', [$orderId]);
        self::assertIsString($returnId);
        $this->dispatch(new CompleteRefund($orderId, 4, 'Przelew wysłany', 'kc-staff-2', 'bartek', $returnId));
        $this->connection->executeStatement("UPDATE ordering_order_return SET refund_due_at = now() - interval '1 day' WHERE id = ?", [$returnId]);

        $order = $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['returned', 5, []], [$order['status'], $order['version'], $order['allowedTransitions']]);
        foreach (['shippedAt', 'returnedAt'] as $moment) {
            self::assertUtc($order[$moment]);
        }
        self::assertNull($order['deliveredAt'], 'returned from shipped, never delivered');
        self::assertNull($order['refund'], 'the refund of a return is on the return');
        self::assertIsArray($order['returns']);
        self::assertIsArray($order['returns'][0]);
        $refund = $order['returns'][0]['refund'];
        self::assertIsArray($refund);
        self::assertSame([false, 'kc-staff-2', 'bartek', 'Przelew wysłany'], [$refund['overdue'], $refund['completedByStaffId'], $refund['completedByUsername'], $refund['note']]);
        self::assertUtc($refund['completedAt']);
        self::assertFalse($order['canCompleteRefund']);
        self::assertIsArray($order['history']);
        self::assertSame(['new', 'paid', 'shipped', 'returned'], array_column($order['history'], 'to'), 'the completion of a refund adds no entry');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownOrders(): iterable
    {
        yield 'an unknown order' => [self::UNKNOWN_ORDER];
        yield 'an id that is no UUID' => ['R-100001'];
        yield 'a UUID with a suffix' => [self::UNKNOWN_ORDER.'0'];
    }

    #[DataProvider('unknownOrders')]
    public function testAnUnknownOrderIsA404(string $orderId): void
    {
        $this->assertProblem(404, $this->getJson($this->path($orderId), self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function nonViewers(): iterable
    {
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
        yield 'no staff role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('nonViewers')]
    public function testMarketingAndStaffWithoutARoleAreForbiddenAlsoForAnUnknownOrder(array $roles): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertProblem(403, $this->getJson($this->path($orderId), self::staff($roles)));
        self::assertStringNotContainsString('Kowalski', (string) $this->response()->getContent());
        $this->assertProblem(403, $this->getJson($this->path(self::UNKNOWN_ORDER), self::staff($roles)));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertUnauthorized($this->getJson($this->path($orderId), null));
        $this->assertUnauthorized($this->getJson($this->path($orderId), TestTokenFactory::customer()));
    }

    private function path(string $orderId): string
    {
        return '/api/v1/admin/orders/'.$orderId;
    }
}
