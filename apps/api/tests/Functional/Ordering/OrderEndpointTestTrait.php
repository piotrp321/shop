<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Tests\Functional\Cart\CartEndpointTestTrait;
use App\Tests\Integration\Ordering\OrderingFixture;

/**
 * What the tests of the order endpoints share, on top of the cart helpers (client, variants with a price and a stock,
 * problem, violation, `Cache-Control` and schema checks): a placement with its `Idempotency-Key`, a valid body (with
 * the free delivery method FREE_DELIVERY, so the totals are those of the goods), and the rows an order leaves. On
 * shop_test, rolled back after each test.
 */
trait OrderEndpointTestTrait
{
    use CartEndpointTestTrait;

    private const string KEY = 'checkout-0192f0c4-7c1a-7c4e-9a6e-000000000001';

    /** An active delivery method that costs nothing, created by place() (docs/features/delivery/spec.md, W5). */
    private const string FREE_DELIVERY = OrderingFixture::FREE_DELIVERY_METHOD;

    /** What the order of a valid body keeps of the contact and the address (trimmed, the phone as +48 and 9 digits). */
    private const array CONTACT = [
        'fullName' => 'Anna Nowak',
        'phone' => '+48600100200',
        'shippingAddress' => ['street' => 'ul. Długa 5/3', 'postalCode' => '00-950', 'city' => 'Warszawa', 'country' => 'PL'],
    ];

    /**
     * POST of an order. An array body is sent as JSON (a float keeps its fraction: 2.0 stays 2.0), a string as it is;
     * a null key sends no header. The delivery method FREE_DELIVERY of details() exists from the first placement of a
     * test on.
     *
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function place(string $path, array|string $body, ?string $key = self::KEY, ?string $token = null, string $contentType = 'application/json'): array
    {
        OrderingFixture::freeDeliveryMethod($this->connection);
        $server = ['CONTENT_TYPE' => $contentType];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request('POST', $path, server: $server, content: \is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION) : $body);
        $this->entityManager->clear();

        $content = (string) $this->client->getResponse()->getContent();
        $decoded = '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The fields of the contact and the address of a valid body, as a customer sends them (with spaces to trim and
     * a phone with separators), with the given expected total, the free delivery method and the lines the checkout
     * showed (spec cart-order-consistency, Z1).
     *
     * @param list<array{string, int}> $expectedLines variant id and quantity, as CartFixture takes the lines of a cart
     *
     * @return array<string, mixed>
     */
    private static function details(int $expectedTotalGross, array $expectedLines): array
    {
        return [
            'fullName' => '  Anna Nowak ',
            'phone' => '600 100-200',
            'street' => ' ul. Długa 5/3',
            'postalCode' => '00-950',
            'city' => 'Warszawa ',
            'expectedTotalGross' => $expectedTotalGross,
            'deliveryMethodId' => self::FREE_DELIVERY,
            'expectedLines' => OrderingFixture::expected($expectedLines),
        ];
    }

    /**
     * @param array<mixed> $order
     */
    private function assertOrderView(array $order): void
    {
        self::assertMatchesSchema('OrderView', $order);
        self::assertIsString($order['orderId']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $order['orderId']);
        self::assertIsString($order['number']);
        self::assertMatchesRegularExpression('/^R-[1-9][0-9]{5,}$/D', $order['number']);
        self::assertSame('new', $order['status']);
        self::assertIsString($order['placedAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D', $order['placedAt'], 'RFC 3339 in UTC');
        self::assertEqualsWithDelta(time(), new \DateTimeImmutable($order['placedAt'])->getTimestamp(), 60);
        self::assertIsString($order['paymentDeadline']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D', $order['paymentDeadline'], 'RFC 3339 in UTC');
        self::assertSame(30 * 60, new \DateTimeImmutable($order['paymentDeadline'])->getTimestamp() - new \DateTimeImmutable($order['placedAt'])->getTimestamp(), 'the deadline is 30 minutes after the placement');
        self::assertArrayHasKey('accessToken', $order);
        self::assertNull($this->response()->headers->get('Location'), 'an order cannot be read after it is placed');
    }

    /**
     * The details for the invoice stored with an order, decoded (JSONB keeps its own order of the keys), or null.
     */
    private function storedBillingDetails(mixed $orderId): mixed
    {
        $stored = $this->connection->fetchOne('SELECT billing_details FROM ordering_order WHERE id = ?', [$orderId]);
        if (null === $stored) {
            return null;
        }
        self::assertIsString($stored);

        return json_decode($stored, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function orders(): int
    {
        return OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM ordering_order');
    }

    private function reservations(): int
    {
        return OrderingFixture::count($this->connection, 'SELECT COUNT(*) FROM inventory_reservation');
    }

    /**
     * A 409 with the stable `type` of its cause (`tag:piotrp321.github.io,2026:shop/problems/<slug>`) and the Polish `detail`.
     *
     * @param array<mixed> $problem
     */
    private function assertConflict(string $slug, string $detail, array $problem): void
    {
        $this->assertProblem(409, $detail, $problem);
        self::assertSame('tag:piotrp321.github.io,2026:shop/problems/'.$slug, $problem['type'] ?? null);
        self::assertNotSame('', $problem['detail'] ?? '');

        self::assertContains($problem['type'], self::conflictTypesOfTheSpecification(), 'the type is in the enum of OrderConflictProblem');
    }

    /**
     * @return list<mixed> the `enum` of `type` in the schema `OrderConflictProblem` of `openapi.json`
     */
    private static function conflictTypesOfTheSpecification(): array
    {
        $node = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach (['components', 'schemas', 'OrderConflictProblem', 'properties', 'type', 'enum'] as $key) {
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node, 'openapi.json has OrderConflictProblem');
            $node = $node[$key];
        }
        self::assertIsArray($node);

        return array_values($node);
    }

    /**
     * A 409 that has only the problem keys and the fixed detail, and none of the data of the order that used the key.
     *
     * @param array<mixed> $problem
     * @param array<mixed> $earlier the order that used the key
     */
    private function assertKeyReused(array $problem, array $earlier): void
    {
        $this->assertConflict('idempotency-key-reused', 'Ten klucz żądania był już użyty dla innego zamówienia.', $problem);
        self::assertSame(['type', 'title', 'status', 'detail'], array_keys($problem));
        $body = (string) $this->response()->getContent();
        foreach (['orderId', 'number', 'email'] as $field) {
            self::assertIsString($earlier[$field]);
            self::assertStringNotContainsString($earlier[$field], $body);
        }
    }
}
