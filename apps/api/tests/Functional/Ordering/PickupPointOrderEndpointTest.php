<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Security\TestTokenFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * Where an order goes (docs/features/checkout-delivery/spec.md): a copy of the chosen pickup point instead of the
 * address (D8, D9), the billing details required with a point (D12), the kind of the method matching the destination,
 * and the address saved on the account only when the customer asked for it (D3).
 */
final class PickupPointOrderEndpointTest extends WebTestCase
{
    use Factories;
    use OrderEndpointTestTrait;

    private const string GUEST_PATH = '/api/v1/orders';
    private const string CUSTOMER_PATH = '/api/v1/me/orders';
    private const array BILLING = ['type' => 'person', 'name' => 'Anna Nowak', 'nip' => null, 'street' => 'Polna 2', 'postalCode' => '31-000', 'city' => 'Kraków'];
    private const array POINT = ['code' => 'KRA001', 'name' => 'Punkt Kraków Rynek', 'street' => 'Rynek Główny 1', 'postalCode' => '31-042', 'city' => 'Kraków', 'openingHours' => 'pn–pt 8–20'];

    public function testAGuestOrderToAPointKeepsACopyOfThePointAndNoAddress(): void
    {
        [$body, $pointId] = $this->pickupBody();

        $order = $this->place(self::GUEST_PATH, $body);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(self::POINT, $order['pickupPoint']);
        self::assertNull($order['shippingAddress']);
        self::assertSame(
            ['street' => null, 'postal_code' => null, 'city' => null, 'point' => self::POINT],
            $this->storedDestination($order['orderId']),
        );
        // The copy stays when the point changes later.
        $this->connection->executeStatement("UPDATE delivery_pickup_point SET name = 'Inna nazwa' WHERE id = ?", [$pointId]);
        self::assertEquals(self::POINT, $this->storedDestination($order['orderId'])['point']);
        self::assertEquals(self::BILLING, $this->storedBillingDetails($order['orderId']));
    }

    public function testAnOrderWithACourierKeepsTheAddressAndNoPoint(): void
    {
        $shoes = $this->variant(12_300, 10);
        $cart = CartFixture::cart($this->connection, lines: [[$shoes, 1]]);

        $order = $this->place(self::GUEST_PATH, ['cartId' => $cart, 'email' => 'jan@example.com', ...self::details(12_300, [[$shoes, 1]])]);

        self::assertResponseStatusCodeSame(201);
        self::assertNull($order['pickupPoint']);
        self::assertSame(self::CONTACT, array_intersect_key($order, self::CONTACT));
        self::assertNull($this->storedDestination($order['orderId'])['point']);
    }

    public function testTheDestinationHasToMatchTheKindOfTheMethodAndPlacesNothing(): void
    {
        [$body, $pointId] = $this->pickupBody();
        $address = ['street' => 'ul. Długa 5/3', 'postalCode' => '00-950', 'city' => 'Warszawa'];

        $this->assertViolations([['street', 'Przy odbiorze w punkcie nie podawaj adresu dostawy.']], $this->place(self::GUEST_PATH, [...$body, 'street' => 'ul. Długa 5/3']));
        $this->assertViolations([['billingDetails', 'Przy odbiorze w punkcie podaj dane do faktury.']], $this->place(self::GUEST_PATH, [...$body, 'billingDetails' => null]));
        // A point with a courier method, an address with a method of points, a point that does not exist.
        $this->assertProblem(422, 'Wybrany sposób dostawy wymaga innego miejsca dostawy. Odśwież stronę i wybierz go ponownie.', $this->place(self::GUEST_PATH, [...$body, 'deliveryMethodId' => self::FREE_DELIVERY]));
        $courier = array_diff_key($body, ['pickupPointId' => true]);
        $this->assertProblem(422, 'Wybrany sposób dostawy wymaga innego miejsca dostawy. Odśwież stronę i wybierz go ponownie.', $this->place(self::GUEST_PATH, [...$courier, ...$address]));
        $this->assertProblem(422, 'Wybierz dostępny punkt odbioru.', $this->place(self::GUEST_PATH, [...$body, 'pickupPointId' => Uuid::v7()->toRfc4122()]));
        $this->assertViolations([['pickupPointId', 'Wybierz dostępny punkt odbioru.']], $this->place(self::GUEST_PATH, [...$body, 'pickupPointId' => 'abc']));
        $this->assertViolations([['pickupPointId', 'Wybierz dostępny punkt odbioru.']], $this->place(self::GUEST_PATH, [...$body, 'pickupPointId' => '']));

        self::assertSame(0, $this->orders());
        self::assertNotSame('', $pointId);
    }

    public function testACustomerSavesTheAddressOfTheOrderWhenAsked(): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $this->place(self::CUSTOMER_PATH, [...self::details(12_300, [[$shoes, 1]]), 'saveAddress' => true], token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(201);

        self::assertSame(
            [['full_name' => 'Anna Nowak', 'street' => 'ul. Długa 5/3', 'city' => 'Warszawa', 'is_default' => true]],
            $this->connection->fetchAllAssociative('SELECT full_name, street, city, is_default FROM customer_address WHERE customer_id = ?', [TestTokenFactory::CUSTOMER_ID]),
        );
    }

    public function testWithoutTheRequestOrAsAGuestNoAddressIsSaved(): void
    {
        $shoes = $this->variant(12_300, 10);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$shoes, 1]]);
        $cart = CartFixture::cart($this->connection, lines: [[$shoes, 1]]);

        $this->place(self::CUSTOMER_PATH, self::details(12_300, [[$shoes, 1]]), token: TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(201);
        $this->place(self::GUEST_PATH, ['cartId' => $cart, 'email' => 'jan@example.com', ...self::details(12_300, [[$shoes, 1]]), 'saveAddress' => true], key: 'checkout-0192f0c4-7c1a-7c4e-9a6e-000000000002');
        self::assertResponseStatusCodeSame(201);

        self::assertSame(0, $this->savedAddresses());
    }

    /**
     * A guest body for an order to a new pickup point with a new method of points that costs nothing.
     *
     * @return array{array<string, mixed>, string}
     */
    private function pickupBody(): array
    {
        $shoes = $this->variant(12_300, 10);
        $cart = CartFixture::cart($this->connection, lines: [[$shoes, 1]]);
        $method = OrderingFixture::deliveryMethod($this->connection, name: 'Punkty testowe');
        $this->connection->executeStatement("UPDATE delivery_method SET kind = 'pickup_point' WHERE id = ?", [$method]);
        $pointId = Uuid::v7()->toRfc4122();
        $this->connection->insert('delivery_pickup_point', ['id' => $pointId, 'code' => self::POINT['code'], 'name' => self::POINT['name'], 'street' => self::POINT['street'], 'postal_code' => self::POINT['postalCode'], 'city' => self::POINT['city'], 'opening_hours' => self::POINT['openingHours']]);
        $details = array_diff_key(self::details(12_300, [[$shoes, 1]]), ['street' => true, 'postalCode' => true, 'city' => true]);

        return [['cartId' => $cart, 'email' => 'jan@example.com', ...$details, 'deliveryMethodId' => $method, 'pickupPointId' => $pointId, 'billingDetails' => self::BILLING], $pointId];
    }

    /**
     * @return array{street: ?string, postal_code: ?string, city: ?string, point: mixed}
     */
    private function storedDestination(mixed $orderId): array
    {
        $row = $this->connection->fetchAssociative('SELECT street, postal_code, city, pickup_point FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsArray($row);
        $stored = $row['pickup_point'];
        self::assertTrue(null === $stored || \is_string($stored));
        $point = null === $stored ? null : json_decode($stored, true, flags: \JSON_THROW_ON_ERROR);
        if (\is_array($point)) {
            $point = array_replace(array_fill_keys(array_keys(self::POINT), null), $point);
        }

        /** @var array{street: ?string, postal_code: ?string, city: ?string, point: mixed} */
        return ['street' => $row['street'], 'postal_code' => $row['postal_code'], 'city' => $row['city'], 'point' => $point];
    }

    private function savedAddresses(): int
    {
        return OrderingFixture::count($this->connection, 'SELECT count(*) FROM customer_address');
    }
}
