<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cart;

use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The cart of the customer of the token (/api/v1/me/cart…).
 */
final class CustomerCartEndpointTest extends WebTestCase
{
    use CartEndpointTestTrait;
    use Factories;

    public function testACustomerWithoutACartReadsAnEmptyCartWithoutIdAndNothingIsCreated(): void
    {
        $view = $this->request('GET', '/api/v1/me/cart', token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertSame(['id' => null, 'lines' => [], 'totals' => ['subtotalGross' => 0, 'discountGross' => 0, 'gross' => 0, 'currency' => 'PLN', 'itemCount' => 0], 'hasExcludedLines' => false, 'discount' => null, 'delivery' => null, 'cartPromotion' => null, 'freeDelivery' => null], $view);
        self::assertMatchesSchema('CartView', $view);

        self::assertSame(['itemCount' => 0], $this->request('GET', '/api/v1/me/cart/summary', token: TestTokenFactory::customer()));
        $this->assertNoStore();

        $removed = $this->request('DELETE', '/api/v1/me/cart/items/'.Uuid::v7(), token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(200);
        self::assertNull($removed['id']);

        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM cart_cart WHERE customer_id = ?', [TestTokenFactory::CUSTOMER_ID]));
    }

    public function testTheFirstAdditionCreatesTheCartOfTheCustomerWhoThenChangesAndRemovesItems(): void
    {
        $token = TestTokenFactory::customer();
        $shoes = $this->variant(19_999, 10);
        $cap = $this->variant(4_990, 10);

        $added = $this->request('POST', '/api/v1/me/cart/items', json_encode(['variantId' => $shoes, 'quantity' => 2], \JSON_THROW_ON_ERROR), $token);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertMatchesSchema('CartView', $added);
        $cartId = $this->connection->fetchOne("SELECT id FROM cart_cart WHERE customer_id = ? AND owner_type = 'customer' AND expires_at > now() + interval '179 days'", [TestTokenFactory::CUSTOMER_ID]);
        self::assertSame($cartId, $added['id']);

        $this->request('POST', '/api/v1/me/cart/items', json_encode(['variantId' => $cap, 'quantity' => 1], \JSON_THROW_ON_ERROR), $token);
        $changed = $this->request('PUT', '/api/v1/me/cart/items/'.$shoes, '{"quantity": 5}', $token);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertSame(['subtotalGross' => 5 * 19_999 + 4_990, 'discountGross' => 0, 'gross' => 5 * 19_999 + 4_990, 'currency' => 'PLN', 'itemCount' => 6], $changed['totals']);

        $removed = $this->request('DELETE', '/api/v1/me/cart/items/'.$cap, null, $token);
        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertSame($removed, $this->request('GET', '/api/v1/me/cart', token: $token));
        self::assertSame(['itemCount' => 5], $this->request('GET', '/api/v1/me/cart/summary', token: $token));
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM cart_cart WHERE customer_id = ?', [TestTokenFactory::CUSTOMER_ID]));
    }

    public function testEachCustomerHasOwnCart(): void
    {
        $variant = $this->variant();
        $this->request('POST', '/api/v1/me/cart/items', json_encode(['variantId' => $variant, 'quantity' => 1], \JSON_THROW_ON_ERROR), TestTokenFactory::customer());

        $other = $this->request('GET', '/api/v1/me/cart', token: TestTokenFactory::customer(['sub' => 'another-customer', 'email' => 'anna@example.com']));

        self::assertNull($other['id']);
        self::assertSame([], $other['lines']);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function operations(): iterable
    {
        $variant = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
        yield 'get' => ['GET', '/api/v1/me/cart', null];
        yield 'add' => ['POST', '/api/v1/me/cart/items', '{"variantId": "'.$variant.'", "quantity": 1}'];
    }

    #[DataProvider('operations')]
    public function testWithoutATokenOrWithAStaffTokenItIs401(string $method, string $path, ?string $body): void
    {
        $carts = $this->connection->fetchOne('SELECT COUNT(*) FROM cart_cart');
        foreach ([null, TestTokenFactory::staff(['admin']), 'abc'] as $token) {
            $this->assertProblem(401, 'Wymagane jest uwierzytelnienie.', $this->request($method, $path, $body, $token));
            self::assertSame('Bearer', $this->response()->headers->get('WWW-Authenticate'));
        }
        self::assertSame($carts, $this->connection->fetchOne('SELECT COUNT(*) FROM cart_cart'));
    }
}
