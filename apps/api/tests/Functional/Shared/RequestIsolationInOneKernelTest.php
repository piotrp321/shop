<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Functional\Ordering\OrderEndpointTestTrait;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Support\Security\TestTokenFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The worker mode of FrankenPHP (docs/features/api-runtime/spec.md, R7, P14): one kernel serves the requests of a thread
 * one after another, its services reset at the start of the next request (`kernel.reset`) and the request terminated, as
 * the client without reboot does here. Requests of different callers interleaved on that kernel see only their own
 * identity and data: two customers, a guest, a member of the staff, carts and orders.
 */
final class RequestIsolationInOneKernelTest extends WebTestCase
{
    use Factories;
    use OrderEndpointTestTrait;

    private const string OTHER = 'another-customer';

    public function testCallersInterleavedOnOneKernelSeeOnlyTheirOwnIdentityAndData(): void
    {
        $shoes = $this->variant(12_300, 10);
        $map = $this->variant(1_230, 10, 'Mapa');
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        CartFixture::cart($this->connection, customerId: self::OTHER, lines: [[$map, 2]]);
        $guestCart = CartFixture::cart($this->connection, lines: [[$map, 1]]);
        $customer = TestTokenFactory::customer();
        $other = TestTokenFactory::customer(['sub' => self::OTHER, 'email' => 'anna@example.com']);
        $staff = TestTokenFactory::staff(['admin']);

        self::assertSame([[$shoes, 1]], $this->lines($this->request('GET', '/api/v1/me/cart', token: $customer)));
        self::assertSame([[$map, 2]], $this->lines($this->request('GET', '/api/v1/me/cart', token: $other)));
        $this->request('GET', '/api/v1/me/cart');
        self::assertResponseStatusCodeSame(401, 'the customer of the previous request is not the caller of this one');

        $this->request('GET', '/api/v1/admin/orders', token: $staff);
        self::assertResponseStatusCodeSame(200);
        $this->request('GET', '/api/v1/admin/orders', token: $customer);
        self::assertResponseStatusCodeSame(401, 'a customer token is not a staff token, whoever came before');
        $this->request('GET', '/api/v1/admin/orders');
        self::assertResponseStatusCodeSame(401);

        $guestOrder = $this->place('/api/v1/orders', ['cartId' => $guestCart, 'email' => 'gosc@example.com', ...self::details(1_230, [[$map, 1]])], 'checkout-guest');
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($guestOrder['accessToken']);
        $customerOrder = $this->place('/api/v1/me/orders', self::details(12_300, [[$shoes, 1]]), 'checkout-customer', $customer);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('jan.kowalski@example.com', $customerOrder['email']);
        self::assertNull($customerOrder['accessToken'], 'the access token of the guest before does not pass to the customer');
        self::assertSame(self::CONTACT, array_intersect_key($customerOrder, self::CONTACT));
        self::assertNotSame($guestOrder['orderId'], $customerOrder['orderId']);
        self::assertIsString($customerOrder['orderId']);

        self::assertSame([], $this->request('GET', '/api/v1/me/orders', token: $other)['items'], 'the other customer sees none of the orders');
        $orders = $this->request('GET', '/api/v1/me/orders', token: $customer)['items'];
        self::assertIsArray($orders);
        self::assertSame([$customerOrder['orderId']], array_column($orders, 'orderId'));
        $this->request('GET', '/api/v1/me/orders/'.$customerOrder['orderId'], token: $other);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([[$map, 2]], $this->lines($this->request('GET', '/api/v1/me/cart', token: $other)), 'the cart of the other customer is untouched');
    }

    /**
     * @param array<mixed> $cart
     *
     * @return list<array{mixed, mixed}>
     */
    private function lines(array $cart): array
    {
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($cart['lines']);

        return array_values(array_map(static fn (mixed $line): array => \is_array($line) ? [$line['variantId'], $line['quantity']] : [null, null], $cart['lines']));
    }
}
