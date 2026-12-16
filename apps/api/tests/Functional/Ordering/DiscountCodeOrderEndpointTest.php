<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineDiscountCodeRepository;
use App\Tests\Factory\DiscountCodeFactory;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * POST /api/v1/orders and /api/v1/me/orders with a discount code (DISCOUNT-CODES, "Ordering", "API"): the order with
 * the copy of the code and the discount of its lines, the usage of the code, each 409 of a rejected code, a blank code
 * as none, a replay without a second usage, the payment amount after the discount, the release of the usage on expiry
 * and the order views of the customer and the panel.
 */
final class DiscountCodeOrderEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;
    use OrderEndpointTestTrait;

    private const string PATH = '/api/v1/orders';
    private const string CUSTOMER_PATH = '/api/v1/me/orders';
    private const string EMAIL = 'anna.nowak@example.com';

    /** @var array<string, list<array{string, int}>> the lines of each guest cart of the test, as its checkout shows them */
    private array $shown = [];

    public function testAGuestPlacesAnOrderWithACodeAndItsUsageIsRecorded(): void
    {
        $code = $this->code(['code' => 'WITAJ-F1', 'value' => 10]);
        [$shoes, $map, $cart] = $this->cart();

        // 2 × 123,00 + 1 × 12,30 = 258,30 zł; 10 % is 25,83 zł.
        $order = $this->place(self::PATH, $this->body($cart, 25_830 - 2_583, ' witaj-f1 '));

        self::assertResponseStatusCodeSame(201);
        $this->assertOrderView($order);
        self::assertSame(self::CONTACT, array_intersect_key($order, self::CONTACT));
        self::assertSame(['code' => 'WITAJ-F1', 'kind' => 'percent', 'value' => 10, 'amountGross' => 2_583], $order['discount']);
        [$first, $second] = [self::line($order, 0), self::line($order, 1)];
        self::assertSame([$shoes, 24_600], [$first['variantId'], $first['grossBeforeDiscount']]);
        self::assertSame([$map, 1_230], [$second['variantId'], $second['grossBeforeDiscount']]);
        self::assertSame(2_583, self::int($first['discountGross']) + self::int($second['discountGross']), 'the discount is allocated over the lines');
        foreach ([$first, $second] as $line) {
            self::assertSame(self::int($line['grossBeforeDiscount']) - self::int($line['discountGross']), $line['lineGross']);
        }
        self::assertIsArray($order['totals']);
        self::assertSame(23_247, $order['totals']['gross']);
        self::assertSame(23_247, self::int($order['totals']['net']) + self::int($order['totals']['vat']));
        self::assertSame(1, $this->activeUses($code));
        self::assertIsString($order['orderId']);
        self::assertSame(1, OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM pricing_discount_code_usage WHERE order_id = ? AND code_id = ?', [$order['orderId'], $code->id()->toString()]));
        self::assertSame(['WITAJ-F1', 'percent', 10, 2_583], $this->connection->fetchNumeric('SELECT discount_code, discount_kind, discount_value, discount_gross FROM ordering_order WHERE id = ?', [$order['orderId']]));
    }

    public function testAnUnknownDisabledOrExpiredCodeIsInvalidAndNothingIsPlaced(): void
    {
        $this->code(['code' => 'OFF-F3', 'enabled' => false]);
        $this->code(['code' => 'OLD-F3', 'startsAt' => '-10 days', 'endsAt' => '-1 day']);

        // A text that cannot be a code (too short, a NUL, a line separator inside) is an unknown code, never a 500.
        foreach (['NO-SUCH-CODE', 'off-f3', 'OLD-F3', 'x', "OFF\0-F3", "OFF\u{2028}F3", 'ŻÓŁW-10'] as $text) {
            [$shoes, , $cart] = $this->cart();

            $problem = $this->place(self::PATH, $this->body($cart, 25_830, $text), key: 'key-'.bin2hex($text));

            $this->assertConflict('discount-code-invalid', 'Ten kod jest nieprawidłowy albo nieaktywny.', $problem);
            self::assertArrayNotHasKey('minimumOrderGross', $problem);
            $this->assertNothingPlaced($cart, $shoes);
        }
    }

    public function testASubtotalBelowTheMinimumIsAConflictWithTheMinimum(): void
    {
        $this->code(['code' => 'BIG-F5', 'minimumOrderGross' => 30_000]);
        [$shoes, , $cart] = $this->cart();

        $problem = $this->place(self::PATH, $this->body($cart, 25_830, 'BIG-F5'));

        $this->assertConflict('discount-code-below-minimum', 'Ten kod działa przy zamówieniu od 300,00 zł.', $problem);
        self::assertSame(30_000, $problem['minimumOrderGross'] ?? null);
        $this->assertNothingPlaced($cart, $shoes);
    }

    public function testABlankCodeIsNoCode(): void
    {
        foreach (['missing' => null, 'null' => 'null', 'empty' => '', 'spaces' => " \u{00A0}\t"] as $case => $text) {
            [, , $cart] = $this->cart();
            $body = $this->body($cart, 25_830, 'null' === $text ? null : $text);
            if ('missing' === $case) {
                unset($body['discountCode']);
            }

            $order = $this->place(self::PATH, $body, key: 'key-'.$case);

            self::assertResponseStatusCodeSame(201, $case);
            self::assertNull($order['discount'], $case);
            self::assertIsArray($order['totals']);
            self::assertSame(25_830, $order['totals']['gross'], $case);
        }
        self::assertSame(0, OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM pricing_discount_code_usage'));
    }

    public function testACustomerPlacesAnOrderWithACodeAndSeesTheDiscountInTheHistory(): void
    {
        $this->code(['code' => 'KLIENT-F9', 'kind' => DiscountKind::Amount, 'value' => 5_000, 'minimumOrderGross' => 20_000]);
        [$shoes, $map] = $this->products();
        CartFixture::cart($this->connection, customerId: 'kc-sub-discount', lines: [[$shoes, 2], [$map, 1]]);
        $token = TestTokenFactory::customer(['sub' => 'kc-sub-discount']);

        $order = $this->place(self::CUSTOMER_PATH, [...self::details(20_830, [[$shoes, 2], [$map, 1]]), 'discountCode' => 'klient-f9'], token: $token);

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($order['orderId']);
        $this->client->request('GET', self::CUSTOMER_PATH.'/'.$order['orderId'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        $detail = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($detail);
        self::assertMatchesSchema('CustomerOrder', $detail);
        self::assertSame(['code' => 'KLIENT-F9', 'kind' => 'amount', 'value' => 5_000, 'amountGross' => 5_000], $detail['discount']);
        self::assertSame(5_000, self::int(self::line($detail, 0)['discountGross']) + self::int(self::line($detail, 1)['discountGross']));
        self::assertArrayNotHasKey('promotion', self::line($detail, 0), 'the store does not see the promotion');
        self::assertIsArray($detail['totals']);
        self::assertSame(20_830, $detail['totals']['gross']);
    }

    public function testThePanelSeesTheDiscountAndThePromotionOfALine(): void
    {
        $this->code(['code' => 'PANEL-F10']);
        [$shoes, $map] = $this->products();
        $promotion = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6f10';
        $this->connection->executeStatement("INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, 'Jesień', 'catalog', 'percent', 20, false, true, true, true, NOW() - interval '1 hour', NOW() + interval '1 day', NOW(), NOW(), 1)", [$promotion]);
        $this->connection->executeStatement('INSERT INTO pricing_promotion_variant (promotion_id, variant_id) VALUES (?, ?)', [$promotion, $shoes]);
        $cart = CartFixture::cart($this->connection, lines: [[$shoes, 2], [$map, 1]]);
        $this->shown[$cart] = [[$shoes, 2], [$map, 1]];
        // 2 × 98,40 (123,00 less 20 %) + 12,30 = 209,10 zł; 10 % is 20,91 zł.
        $order = $this->place(self::PATH, $this->body($cart, 20_910 - 2_091, 'PANEL-F10'));
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($order['orderId']);

        $this->client->request('GET', '/api/v1/admin/orders/'.$order['orderId'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE])]);

        self::assertResponseIsSuccessful();
        $detail = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($detail);
        self::assertSame(['code' => 'PANEL-F10', 'kind' => 'percent', 'value' => 10, 'amountGross' => 2_091], $detail['discount']);
        self::assertSame(['name' => 'Jesień', 'percentOff' => 20, 'amountOff' => null, 'regularUnitGross' => 12_300], self::line($detail, 0)['promotion']);
        self::assertSame([9_840, 19_680], [self::line($detail, 0)['unitGross'], self::line($detail, 0)['grossBeforeDiscount']]);
        self::assertNull(self::line($detail, 1)['promotion']);
        self::assertIsArray($detail['totals']);
        self::assertSame(18_819, $detail['totals']['gross']);
    }

    public function testACartPromotionIsAppliedWithoutACodeAndCopiedToTheOrderOfTheCustomerAndThePanel(): void
    {
        $promotion = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6f20';
        $this->connection->executeStatement("INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES (?, 'Koszyk -10%', 'cart', 'percent', 10, 10000, true, false, false, true, NOW() - interval '1 hour', NOW() + interval '1 day', NOW(), NOW(), 1)", [$promotion]);
        [, , $cart] = $this->cart();

        // 258,30 zł less 10 % (25,83 zł).
        $order = $this->place(self::PATH, $this->body($cart, 25_830 - 2_583));

        self::assertResponseStatusCodeSame(201);
        $this->assertOrderView($order);
        self::assertSame(['name' => 'Koszyk -10%', 'kind' => 'percent', 'value' => 10, 'amountGross' => 2_583], $order['cartPromotion']);
        self::assertNull($order['freeDelivery']);
        self::assertNull($order['discount']);
        self::assertSame(2_583, self::int(self::line($order, 0)['discountGross']) + self::int(self::line($order, 1)['discountGross']));
        self::assertIsString($order['orderId']);
        self::assertSame(
            [$promotion, 'Koszyk -10%', 'percent', 10, 2_583],
            $this->connection->fetchNumeric('SELECT cart_promotion_id, cart_promotion_name, cart_promotion_kind, cart_promotion_value, cart_promotion_gross FROM ordering_order WHERE id = ?', [$order['orderId']]),
        );

        $this->client->request('GET', '/api/v1/admin/orders/'.$order['orderId'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE])]);
        self::assertResponseIsSuccessful();
        $detail = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($detail);
        self::assertSame($order['cartPromotion'], $detail['cartPromotion']);
        self::assertNull($detail['freeDelivery']);
    }

    public function testAValidCodeIsUsedOnlyWithTheMethodWhoseCombinationItWinsAndNeitherOrderIsAConflict(): void
    {
        $code = $this->code(['code' => 'WITAJ-R13', 'value' => 10]);
        $this->connection->executeStatement("INSERT INTO pricing_promotion (id, name, type, benefit_kind, benefit_value, minimum_order_gross, combines_with_catalog, combines_with_cart, combines_with_code, combines_with_free_delivery, starts_at, ends_at, created_at, updated_at, version) VALUES ('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6f21', 'Darmowa dostawa', 'cart', 'free_delivery', NULL, 1, true, true, false, false, NOW() - interval '1 hour', NOW() + interval '1 day', NOW(), NOW(), 1)");
        // 30 zł with a threshold: the free delivery (258,30 zł) beats the code (232,47 + 30 zł). 15 zł without one: the
        // free delivery does not reach it and the code wins (232,47 + 15 zł).
        $courier = OrderingFixture::deliveryMethod($this->connection, 3_000, 100_000);
        $locker = OrderingFixture::deliveryMethod($this->connection, 1_500);
        [, , $first] = $this->cart();
        [, , $second] = $this->cart();

        $withoutCode = $this->place(self::PATH, ['deliveryMethodId' => $courier] + $this->body($first, 25_830, 'WITAJ-R13'));

        self::assertResponseStatusCodeSame(201);
        self::assertNull($withoutCode['discount']);
        self::assertSame(['name' => 'Darmowa dostawa', 'kind' => 'free_delivery', 'value' => null, 'amountGross' => null], $withoutCode['freeDelivery']);
        self::assertSame(0, $this->activeUses($code), 'a code the order does not use takes no usage');

        $withCode = $this->place(self::PATH, ['deliveryMethodId' => $locker] + $this->body($second, 23_247 + 1_500, 'WITAJ-R13'), 'checkout-0192f0c4-7c1a-7c4e-9a6e-000000000002');

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['code' => 'WITAJ-R13', 'kind' => 'percent', 'value' => 10, 'amountGross' => 2_583], $withCode['discount']);
        self::assertNull($withCode['freeDelivery']);
        self::assertSame(1, $this->activeUses($code));
    }

    /**
     * @param array<mixed> $order
     *
     * @return array<mixed>
     */
    private static function line(array $order, int $index): array
    {
        self::assertIsArray($order['lines'] ?? null);
        $line = $order['lines'][$index] ?? null;
        self::assertIsArray($line);

        return $line;
    }

    private static function int(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function code(array $attributes): DiscountCode
    {
        $code = DiscountCodeFactory::createOne($attributes);
        new DoctrineDiscountCodeRepository($this->entityManager)->save($code);

        return $code;
    }

    /**
     * @return array{string, string}
     */
    private function products(): array
    {
        return [$this->variant(12_300, 10, 'Buty Puls'), $this->variant(1_230, 10, 'Mapa')];
    }

    /**
     * A guest cart of 2 × 123,00 zł and 1 × 12,30 zł (258,30 zł).
     *
     * @return array{string, string, string}
     */
    private function cart(): array
    {
        [$shoes, $map] = $this->products();
        $cart = CartFixture::cart($this->connection, lines: [[$shoes, 2], [$map, 1]]);
        $this->shown[$cart] = [[$shoes, 2], [$map, 1]];

        return [$shoes, $map, $cart];
    }

    private function assertNothingPlaced(string $cart, string $shoes, int $ordersBefore = 0): void
    {
        self::assertSame($ordersBefore, $this->orders());
        self::assertSame($ordersBefore, OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM pricing_discount_code_usage'));
        self::assertCount(2, CartFixture::lines($this->connection, $cart), 'the cart keeps its lines');
        self::assertSame([10, 0], OrderingFixture::stock($this->connection, $shoes), 'nothing reserved');
    }

    private function activeUses(DiscountCode $code): int
    {
        return OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM pricing_discount_code_usage WHERE code_id = ? AND released_at IS NULL', [$code->id()->toString()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $cartId, int $expectedTotalGross, ?string $discountCode = null): array
    {
        return ['cartId' => $cartId, 'email' => self::EMAIL, ...self::details($expectedTotalGross, $this->shown[$cartId]), 'discountCode' => $discountCode];
    }
}
