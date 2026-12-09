<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * POST /api/v1/me/orders: the customer of the token places an order of the cart of the customer; the email comes
 * from the token.
 */
final class CustomerOrderEndpointTest extends WebTestCase
{
    use Factories;
    use OrderEndpointTestTrait;
    use OrderRequestViolationCases;

    private const string PATH = '/api/v1/me/orders';
    private const string TOKEN_EMAIL = 'jan.kowalski@example.com';
    private const string OTHER_CUSTOMER = 'another-customer';

    public function testACustomerPlacesAnOrderOfTheCartWithTheEmailOfTheToken(): void
    {
        $shoes = $this->variant(12_300, 10);
        $map = $this->variant(1_230, 5, 'Mapa');
        $cart = CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1], [$map, 3]]);

        $order = $this->place(self::PATH, [...self::details(12_300 + 3 * 1_230, [[$shoes, 1], [$map, 3]]), 'email' => 'someone.else@example.com'], token: TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        $this->assertNoStore();
        $this->assertOrderView($order);
        self::assertSame(self::TOKEN_EMAIL, $order['email'], 'the email of the body is ignored');
        self::assertSame(self::CONTACT, array_intersect_key($order, self::CONTACT));
        self::assertSame([
            ['variantId' => $shoes, 'productName' => 'Buty Puls', 'variantLabel' => '', 'quantity' => 1, 'unitGross' => 12_300, 'grossBeforeDiscount' => 12_300, 'discountGross' => 0, 'lineGross' => 12_300],
            ['variantId' => $map, 'productName' => 'Mapa', 'variantLabel' => '', 'quantity' => 3, 'unitGross' => 1_230, 'grossBeforeDiscount' => 3_690, 'discountGross' => 0, 'lineGross' => 3_690],
        ], $order['lines']);
        self::assertSame(['net' => 13_000, 'vat' => 2_990, 'gross' => 15_990, 'currency' => 'PLN'], $order['totals']);
        self::assertNull($order['accessToken'], 'a customer reaches the order by the token of the session');

        self::assertSame(1, OrderingFixture::count($this->connection, "SELECT COUNT(*) FROM ordering_order WHERE id = ? AND owner_type = 'customer' AND customer_id = ? AND email = ?", [$order['orderId'], TestTokenFactory::CUSTOMER_ID, self::TOKEN_EMAIL]));
        self::assertIsString($order['orderId']);
        $reserved = [$shoes => 1, $map => 3];
        ksort($reserved);
        self::assertSame($reserved, OrderingFixture::reservation($this->connection, $order['orderId']));
        self::assertSame([], CartFixture::lines($this->connection, $cart));
    }

    /**
     * A person as the buyer of the invoice (docs/features/invoicing/spec.md, F1): no NIP.
     */
    public function testACustomerGivesBillingDetailsOfAPerson(): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $billing = ['type' => 'person', 'name' => 'Ewa Wiśniewska', 'nip' => null, 'street' => 'Polna 2', 'postalCode' => '31-000', 'city' => 'Kraków'];

        $order = $this->place(self::PATH, [...self::details(12_300, [[$shoes, 1]]), 'billingDetails' => $billing], token: TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        self::assertEquals($billing, $this->storedBillingDetails($order['orderId']));
    }

    public function testTheKeyOfAnotherCustomerIsAConflictWithoutTheDataOfItsOrder(): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $other = CartFixture::cart($this->connection, customerId: self::OTHER_CUSTOMER, lines: [[$shoes, 1]]);
        $earlier = $this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(201);

        $this->assertKeyReused($this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), token: TestTokenFactory::customer(['sub' => self::OTHER_CUSTOMER, 'email' => 'anna@example.com'])), $earlier);

        self::assertSame([[$shoes, 1]], CartFixture::lines($this->connection, $other));
        self::assertSame(1, $this->orders());
        self::assertSame(1, $this->reservations());
    }

    public function testTheKeyOfAGuestOrderOrWithOtherContentIsAConflict(): void
    {
        $shoes = $this->variant(12_300, 10);
        $guestCart = CartFixture::cart($this->connection, lines: [[$shoes, 1]]);
        $cart = CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $guestOrder = $this->place('/api/v1/orders', ['cartId' => $guestCart, 'email' => self::TOKEN_EMAIL, ...self::details(12_300, [[$shoes, 1]])]);
        self::assertResponseStatusCodeSame(201);

        $this->assertKeyReused($this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), token: TestTokenFactory::customer()), $guestOrder);

        $own = $this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), key: 'own-key', token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(201);
        CartFixture::line($this->connection, $cart, $shoes, 1);
        $this->assertKeyReused($this->place(self::PATH, [...self::details(12_300, [[$shoes, 1]]), 'phone' => '600100201'], key: 'own-key', token: TestTokenFactory::customer()), $own);
        $this->assertKeyReused($this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), key: 'own-key', token: TestTokenFactory::customer(['email' => 'jan@example.com'])), $own);

        self::assertSame([[$shoes, 1]], CartFixture::lines($this->connection, $cart));
        self::assertSame(2, $this->orders());
    }

    public function testACustomerWithoutACartOrWithAnExpiredOneHasAnEmptyCart(): void
    {
        $this->assertConflict('cart-empty', 'Koszyk jest pusty.', $this->place(self::PATH, self::details(0, [[self::LINE_VARIANT, 1]]), token: TestTokenFactory::customer()));

        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, expiresAt: '-1 second', lines: [[$shoes, 1]]);
        $this->assertConflict('cart-empty', 'Koszyk jest pusty.', $this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), token: TestTokenFactory::customer()));

        self::assertSame(0, $this->orders());
        self::assertSame(0, $this->reservations());
    }

    public function testLinesQuantitiesAndPricesInTheBodyAreIgnored(): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);

        $order = $this->place(self::PATH, [
            ...self::details(12_300, [[$shoes, 1]]),
            'lines' => [['variantId' => $shoes, 'quantity' => 5, 'unitGross' => 100]],
            'totals' => ['net' => 81, 'vat' => 19, 'gross' => 100, 'currency' => 'PLN'],
            'unitGross' => 100,
            'price' => 100,
            'cartId' => '0192f0c4-7c1a-7c4e-9a6e-000000000001',
        ], token: TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        self::assertSame([['variantId' => $shoes, 'productName' => 'Buty Puls', 'variantLabel' => '', 'quantity' => 1, 'unitGross' => 12_300, 'grossBeforeDiscount' => 12_300, 'discountGross' => 0, 'lineGross' => 12_300]], $order['lines']);
        self::assertSame(['net' => 10_000, 'vat' => 2_300, 'gross' => 12_300, 'currency' => 'PLN'], $order['totals']);
        self::assertIsString($order['orderId']);
        self::assertSame([$shoes => 1], OrderingFixture::reservation($this->connection, $order['orderId']));
    }

    /**
     * @param array<string, mixed>        $changes
     * @param list<array{string, string}> $violations
     */
    #[DataProvider('invalidCustomerBodies')]
    public function testAnInvalidBodyGivesPolishViolationsAndPlacesNothing(array $changes, array $violations): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $body = self::changed(self::details(12_300, [[$shoes, 1]]), $changes);

        $this->assertViolations($violations, $this->place(self::PATH, [] === $body ? '{}' : $body, token: TestTokenFactory::customer()));

        self::assertSame(0, $this->orders());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'no token' => [null];
        yield 'garbage' => ['abc'];
        yield 'staff token' => ['staff'];
        yield 'expired customer token' => ['expired'];
    }

    #[DataProvider('refusedTokens')]
    public function testWithoutATokenOrWithAStaffTokenItIs401AndPlacesNothing(?string $token): void
    {
        $shoes = $this->variant(12_300, 10);
        $cart = CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $token = match ($token) {
            'staff' => TestTokenFactory::staff(['admin']),
            'expired' => TestTokenFactory::customer(['iat' => time() - 600, 'exp' => time() - 1]),
            default => $token,
        };

        $this->assertProblem(401, 'Wymagane jest uwierzytelnienie.', $this->place(self::PATH, self::details(12_300, [[$shoes, 1]]), token: $token));

        self::assertSame('Bearer', $this->response()->headers->get('WWW-Authenticate'));
        self::assertSame([[$shoes, 1]], CartFixture::lines($this->connection, $cart));
        self::assertSame(0, $this->orders());
    }
}
