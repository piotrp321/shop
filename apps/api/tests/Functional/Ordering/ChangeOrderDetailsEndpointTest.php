<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Domain\GuestOrderEmailCorrected;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Contract\ApiContract;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * PUT /api/v1/admin/orders/{orderId}/details and GET /api/v1/admin/pickup-points on PostgreSQL (shop_test, rolled
 * back after each test) (docs/features/order-edit/spec.md): customer service corrects the contact, the address or the
 * pickup point and the billing details of a new or paid order with its version; the permission comes before the body,
 * then 404, 409 and the fit with the delivery (422 at the field). The rules of the domain (which fields changed, the
 * kind of the delivery) are in OrderDetailsChangeTest.
 */
final class ChangeOrderDetailsEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;
    use RequiredKeyViolationsTrait;

    private const string UNKNOWN_ORDER = '0192f0c4-7c1a-7c4e-9a6e-0000000000ff';
    private const string NOT_CHANGEABLE = 'tag:piotrp321.github.io,2026:shop/problems/order-details-not-changeable';
    private const array COURIER = ['email' => 'jan@example.com', 'fullName' => 'Jan Kowalski', 'phone' => '600100200', 'street' => 'Długa 1', 'postalCode' => '00-950', 'city' => 'Warszawa', 'pickupPointId' => null, 'billingDetails' => null];
    private const array BILLING = ['type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '526-025-02-74', 'street' => 'Polna 2', 'postalCode' => '31-000', 'city' => 'Kraków'];
    private const array POINT = ['code' => 'KRA001', 'name' => 'Punkt Kraków Rynek', 'street' => 'Rynek Główny 1', 'postalCode' => '31-042', 'city' => 'Kraków', 'openingHours' => 'pn–pt 8–20'];
    private const array OTHER_POINT = ['code' => 'KRA002', 'name' => 'Punkt Kraków Dworzec', 'street' => 'Pawia 5', 'postalCode' => '31-154', 'city' => 'Kraków', 'openingHours' => 'pn–nd 6–22'];

    public function testCustomerServiceCorrectsTheDetailsOfAPaidCourierOrderAndTheTimelineShowsTheChange(): void
    {
        [$orderId] = $this->paidOrder();
        $oldToken = $this->tokenOf($orderId);
        $this->clearSentEvents();

        ApiContract::acceptNonCanonicalInput('the e-mail is sent between spaces the API trims');
        $order = $this->change($orderId, ['version' => 2, ...self::COURIER, 'email' => ' Anna.Nowak@example.com ', 'phone' => '+48 601-200-300', 'street' => 'Krótka 2/4', 'billingDetails' => self::BILLING], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], 'ola'));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrder', $order);
        self::assertSame([3, 'paid', true], [$order['version'], $order['status'], $order['canEditDetails']]);
        self::assertSame(['Anna.Nowak@example.com', '+48601200300'], [$order['email'], $order['phone']]);
        self::assertSame(['Anna.Nowak@example.com', '+48601200300', 'Krótka 2/4', 'Firma Żółw sp. z o.o.', '5260250274'], $this->connection->fetchNumeric("SELECT email, phone, street, billing_details->>'name', billing_details->>'nip' FROM ordering_order WHERE id = ?", [$orderId]));
        $details = $this->detailsEntries($order);
        self::assertCount(1, $details);
        self::assertSame('ola', $details[0]['staffUsername']);
        self::assertUtc($details[0]['occurredAt']);
        self::assertSame([
            ['field' => 'email', 'before' => 'jan@example.com', 'after' => 'Anna.Nowak@example.com'],
            ['field' => 'phone', 'before' => '+48600100200', 'after' => '+48601200300'],
            ['field' => 'street', 'before' => 'Długa 1', 'after' => 'Krótka 2/4'],
            ['field' => 'billingType', 'before' => null, 'after' => 'company'],
            ['field' => 'billingName', 'before' => null, 'after' => 'Firma Żółw sp. z o.o.'],
            ['field' => 'billingNip', 'before' => null, 'after' => '5260250274'],
            ['field' => 'billingStreet', 'before' => null, 'after' => 'Polna 2'],
            ['field' => 'billingPostalCode', 'before' => null, 'after' => '31-000'],
            ['field' => 'billingCity', 'before' => null, 'after' => 'Kraków'],
        ], $details[0]['changes']);
        $events = $this->sentEvents();
        self::assertCount(2, $events, 'only the event of the new address, for `events` and for `notifications`');
        foreach ($events as $event) {
            self::assertInstanceOf(GuestOrderEmailCorrected::class, $event);
            self::assertSame(['orderId', 'position', 'occurredAt'], array_keys(get_object_vars($event)), 'neither the token nor the address');
            self::assertSame([$orderId, 0], [$event->orderId, $event->position]);
        }
        $newToken = $this->tokenOf($orderId);
        self::assertNotSame($oldToken, $newToken);
        $this->assertGuestAccess($orderId, $oldToken, 404);
        $this->assertGuestAccess($orderId, $newToken, 200);
        self::assertSame(0, $this->scalarInt("SELECT count(*) FROM ordering_order_details_change WHERE changes::text LIKE '%' || ? || '%' OR changes::text LIKE '%' || ? || '%'", [$oldToken, $newToken]), 'no token in the history');

        $reread = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertSame($details, $this->detailsEntries($reread), 'the entry is stored');
        // The audit entry (docs/features/audit-log/spec.md): the changed fields, the personal data only as a marker.
        $entry = $this->connection->fetchAssociative("SELECT action, permission, route, before, after FROM backoffice_audit_entry WHERE resource_type = 'order' AND resource_id = ?", [$orderId]);
        self::assertIsArray($entry);
        self::assertSame(['updated', 'orders.edit', 'ordering_backoffice_change_details'], [$entry['action'], $entry['permission'], $entry['route']]);
        $changed = ['changed' => true];
        self::assertIsString($entry['after']);
        self::assertIsString($entry['before']);
        $after = json_decode($entry['after'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($after);
        ksort($after);
        $expected = ['email' => $changed, 'phone' => $changed, 'street' => $changed, 'billingType' => 'company', 'billingName' => $changed, 'billingNip' => $changed, 'billingStreet' => $changed, 'billingPostalCode' => $changed, 'billingCity' => $changed];
        ksort($expected);
        self::assertSame($expected, $after);
        $before = json_decode($entry['before'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($before);
        self::assertSame(['billingType' => null], array_intersect_key($before, ['billingType' => true]));
    }

    /**
     * E8: the copy of the contact in the customers of the panel follows only the newest order of the customer.
     */
    public function testTheCopyOfTheCustomerFollowsACorrectionOfItsNewestOrderOnly(): void
    {
        $customerId = 'kc-details-'.Uuid::v7()->toRfc4122();
        $older = OrderingFixture::order($this->connection, customerId: $customerId, paid: true, placedAt: '2026-11-01 10:00:00+00:00');
        $newest = OrderingFixture::order($this->connection, customerId: $customerId, paid: true, placedAt: '2026-11-02 10:00:00+00:00');
        $this->connection->executeStatement(
            "INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
             VALUES (?, 'jan@example.com', 'Jan Kowalski', '+48600100200', 2, 2, 2460, timestamptz '2026-11-01 10:00:00+00', timestamptz '2026-11-02 10:00:00+00', ?)",
            [$customerId, $newest],
        );
        $token = self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]);

        $this->change($older, ['version' => 1, ...self::COURIER, 'email' => 'stary@example.com'], $token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('jan@example.com', $this->connection->fetchOne('SELECT email FROM ordering_customer WHERE customer_id = ?', [$customerId]), 'an older order leaves the copy');

        $this->change($newest, ['version' => 1, ...self::COURIER, 'email' => 'nowy@example.com', 'fullName' => 'Jan Nowak', 'phone' => '601200300'], $token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nowy@example.com', 'Jan Nowak', '+48601200300'], $this->connection->fetchNumeric('SELECT email, full_name, phone FROM ordering_customer WHERE customer_id = ?', [$customerId]));
        self::assertSame([0, null], [\count($this->sentEvents()), $this->connection->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$newest])], 'an order of a customer has no token and the account is its access');
    }

    public function testTheSameDetailsAgainChangeNothingAndKeepTheVersion(): void
    {
        [$orderId] = $this->paidOrder();
        $token = $this->tokenOf($orderId);
        $this->clearSentEvents();

        ApiContract::acceptNonCanonicalInput('the details are sent between spaces the API trims');
        $order = $this->change($orderId, ['version' => 2, ...self::COURIER, 'email' => ' jan@example.com ', 'fullName' => ' Jan Kowalski ', 'phone' => '600 100 200'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $order['version']);
        self::assertSame([], $this->detailsEntries($order));
        self::assertSame(0, $this->scalarInt('SELECT count(*) FROM ordering_order_details_change WHERE order_id = ?', [$orderId]));
        self::assertSame([$token, 0], [$this->tokenOf($orderId), \count($this->sentEvents())], 'no new token and no email');
        self::assertSame(0, $this->scalarInt('SELECT count(*) FROM backoffice_audit_entry WHERE resource_id = ?', [$orderId]), 'no audit entry');
    }

    public function testAnOrderToAPickupPointTakesAnotherPointOrKeepsItsOwn(): void
    {
        [$orderId, $pointId] = $this->pickupOrder();
        $otherId = $this->point(self::OTHER_POINT);
        $token = $this->tokenOf($orderId);
        $this->clearSentEvents();
        $body = ['version' => 2, ...self::COURIER, 'street' => null, 'postalCode' => null, 'city' => null, 'billingDetails' => self::BILLING];

        $kept = $this->change($orderId, ['pickupPointId' => null, 'fullName' => 'Anna Nowak'] + $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$token, 0], [$this->tokenOf($orderId), \count($this->sentEvents())], 'other details of a guest order keep its token and send nothing');
        self::assertIsArray($kept['pickupPoint']);
        self::assertSame(self::POINT['code'], $kept['pickupPoint']['code'], 'null keeps the point');

        $moved = $this->change($orderId, ['version' => 3, 'pickupPointId' => strtoupper($otherId), 'fullName' => 'Anna Nowak'] + $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($moved['pickupPoint']);
        self::assertSame([self::OTHER_POINT['code'], self::OTHER_POINT['name']], [$moved['pickupPoint']['code'], $moved['pickupPoint']['name']]);
        self::assertSame([null, null, null], $this->connection->fetchNumeric('SELECT street, postal_code, city FROM ordering_order WHERE id = ?', [$orderId]));
        $details = $this->detailsEntries($moved);
        self::assertSame([['field' => 'pickupPoint', 'before' => 'Punkt Kraków Rynek (KRA001), Rynek Główny 1, 31-042 Kraków', 'after' => 'Punkt Kraków Dworzec (KRA002), Pawia 5, 31-154 Kraków']], $details[1]['changes']);
        self::assertNotSame($pointId, $otherId);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}> what the body changes, the path and the message
     */
    public static function detailsOfAnotherDelivery(): iterable
    {
        yield 'an address' => [['street' => 'Krótka 2'], 'street', 'Przy odbiorze w punkcie nie podawaj adresu dostawy.'];
        yield 'no billing details' => [['billingDetails' => null], 'billingDetails', 'Przy odbiorze w punkcie podaj dane do faktury.'];
        yield 'an unknown point' => [['pickupPointId' => '0192f0c4-7c1a-7c4e-9a6e-0000000000aa'], 'pickupPointId', 'Wybierz dostępny punkt odbioru.'];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('detailsOfAnotherDelivery')]
    public function testDetailsThatDoNotFitAnOrderToAPointAreA422AtTheField(array $override, string $path, string $message): void
    {
        [$orderId] = $this->pickupOrder();
        $body = [...['version' => 2, ...self::COURIER, 'street' => null, 'postalCode' => null, 'city' => null, 'billingDetails' => self::BILLING], ...$override];

        $problem = $this->change($orderId, $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertSame([$path], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame($message, $problem['violations'][0]['title'] ?? null);
        self::assertSame(2, $this->scalarInt('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function detailsOfACourierOrder(): iterable
    {
        yield 'a point' => [['pickupPointId' => '0192f0c4-7c1a-7c4e-9a6e-0000000000aa'], 'pickupPointId', 'To zamówienie nie ma odbioru w punkcie.'];
        yield 'no city' => [['city' => null], 'city', 'Miejscowość jest wymagana.'];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('detailsOfACourierOrder')]
    public function testDetailsThatDoNotFitACourierOrderAreA422AtTheField(array $override, string $path, string $message): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->change($orderId, [...['version' => 2, ...self::COURIER], ...$override], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertSame([$path], $this->violationPaths(422, $problem));
        self::assertIsArray($problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame($message, $problem['violations'][0]['title'] ?? null);
    }

    public function testAShippedOrderAndAStaleVersionAreConflictsAndChangeNothing(): void
    {
        [$orderId] = $this->paidOrder();
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'marek', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->entityManager->clear();
        $token = self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]);

        $this->assertConflict('about:blank', 'Zamówienie zostało w międzyczasie zmienione.', $this->change($orderId, ['version' => 2, ...self::COURIER, 'city' => 'Kraków'], $token));
        $this->assertConflict(self::NOT_CHANGEABLE, 'Dane można zmienić tylko w zamówieniu nowym albo opłaconym, przed wysyłką.', $this->change($orderId, ['version' => 3, ...self::COURIER, 'city' => 'Kraków'], $token));

        self::assertSame(['Warszawa', 3], $this->connection->fetchNumeric('SELECT city, version FROM ordering_order WHERE id = ?', [$orderId]));
        $order = $this->getJson('/api/v1/admin/orders/'.$orderId, $token);
        self::assertFalse($order['canEditDetails']);
    }

    public function testAnOrderWithoutItsPersonalDataIsAConflict(): void
    {
        [$orderId] = $this->paidOrder();
        $this->connection->executeStatement("UPDATE ordering_order SET email = '', full_name = '', phone = '', street = '', postal_code = '', city = '', version = version + 1 WHERE id = ?", [$orderId]);
        $token = self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]);

        $this->assertConflict(self::NOT_CHANGEABLE, 'Dane osobowe tego zamówienia zostały usunięte.', $this->change($orderId, ['version' => 3, ...self::COURIER], $token));
        self::assertFalse($this->getJson('/api/v1/admin/orders/'.$orderId, $token)['canEditDetails']);
    }

    public function testANewOrderIsCorrected(): void
    {
        [$orderId] = $this->newOrder();

        $order = $this->change($orderId, ['version' => 1, ...self::COURIER, 'postalCode' => '00-951'], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['new', 2], [$order['status'], $order['version']]);
    }

    /**
     * E10: the guest pays a new order with the token of the placement, so its e-mail address waits for the payment;
     * the other details are corrected and the guest still pays.
     */
    public function testTheEmailOfANewGuestOrderIsA422AndItsOtherDetailsAreCorrectedAndItIsStillPaid(): void
    {
        [$orderId] = $this->newOrder();
        $token = $this->tokenOf($orderId);
        $staff = self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]);
        self::assertFalse($this->getJson('/api/v1/admin/orders/'.$orderId, $staff)['emailChangeable']);

        $refused = $this->change($orderId, ['version' => 1, ...self::COURIER, 'email' => 'Jan@example.com', 'fullName' => 'Anna Nowak'], $staff);
        self::assertResponseStatusCodeSame(422, 'the local part is compared exactly');
        self::assertSame([['propertyPath' => 'email', 'title' => 'E-mail zamówienia gościa można poprawić dopiero po jego opłaceniu.']], array_map(static fn (mixed $v): array => \is_array($v) ? ['propertyPath' => $v['propertyPath'] ?? null, 'title' => $v['title'] ?? null] : [], \is_array($refused['violations'] ?? null) ? $refused['violations'] : []));
        self::assertSame(['jan@example.com', 'Jan Kowalski', 1], $this->connection->fetchNumeric('SELECT email, full_name, version FROM ordering_order WHERE id = ?', [$orderId]), 'nothing changed');

        $order = $this->change($orderId, ['version' => 1, ...self::COURIER, 'email' => 'jan@EXAMPLE.com', 'fullName' => 'Anna Nowak'], $staff);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['jan@EXAMPLE.com', 'Anna Nowak', 2], [$order['email'], $order['fullName'], $order['version']], 'the case of the domain is the same mailbox');
        self::assertSame($token, $this->tokenOf($orderId));

        $this->client->request('POST', '/api/v1/orders/'.$orderId.'/payments', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'pay-'.$orderId, 'HTTP_ORDER_ACCESS_TOKEN' => $token], content: '{"provider":"demo-transfer"}');
        self::assertResponseStatusCodeSame(201);
    }

    public function testTheWarehouseMayNotAndThePermissionIsCheckedBeforeTheBodyAndTheOrder(): void
    {
        [$orderId] = $this->paidOrder();
        $warehouse = self::staff([DefaultStaffRoles::WAREHOUSE]);

        $this->assertProblem(403, $this->change($orderId, ['version' => 2, ...self::COURIER, 'city' => 'Kraków'], $warehouse));
        $this->assertProblem(403, $this->change($orderId, '{not json', $warehouse));
        $this->assertProblem(403, $this->change(self::UNKNOWN_ORDER, ['version' => 2, ...self::COURIER], $warehouse));
        $this->assertProblem(403, $this->getJson('/api/v1/admin/pickup-points?query=Kra', $warehouse));

        self::assertFalse($this->getJson('/api/v1/admin/orders/'.$orderId, $warehouse)['canEditDetails'], 'the panel hides the action');
        self::assertSame('Warszawa', $this->connection->fetchOne('SELECT city FROM ordering_order WHERE id = ?', [$orderId]));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertUnauthorized($this->change($orderId, ['version' => 2, ...self::COURIER], null));
        $this->assertUnauthorized($this->change($orderId, ['version' => 2, ...self::COURIER], TestTokenFactory::customer()));
    }

    public function testAnUnknownOrderIsA404(): void
    {
        $this->assertProblem(404, $this->change(self::UNKNOWN_ORDER, ['version' => 2, ...self::COURIER], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        $this->assertProblem(404, $this->change('R-100001', ['version' => 2, ...self::COURIER], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedBodyKeys(): iterable
    {
        return self::omittedKeys(['version', ...array_keys(self::COURIER)]);
    }

    /**
     * @param list<string> $omitted
     */
    #[DataProvider('omittedBodyKeys')]
    public function testAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        [$orderId] = $this->paidOrder();

        $problem = $this->change($orderId, self::bodyWithout(['version' => 2, ...self::COURIER], $omitted), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        $this->assertProblem(422, $problem);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
    }

    public function testABodyThatIsNoJsonIsA400AndAnotherMediaTypeA415(): void
    {
        [$orderId] = $this->paidOrder();

        $this->assertProblem(400, $this->change($orderId, '{"version": 2', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        $this->assertProblem(415, $this->change($orderId, 'version=2', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]), 'text/plain'));
    }

    public function testCustomerServiceSearchesThePickupPoints(): void
    {
        $this->point(self::POINT);

        $found = $this->getJson('/api/v1/admin/pickup-points?query=kraków', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertIsArray($found['items']);
        self::assertContains(self::POINT['code'], array_column($found['items'], 'code'));
    }

    /**
     * A paid guest order to a pickup point with billing details of a person: version 2.
     *
     * @return array{string, string} the order and its point
     */
    private function pickupOrder(): array
    {
        [$variant] = OrderingFixture::variant($this->connection, 10_000, 5);
        $cart = CartFixture::cart($this->connection, expiresAt: '+3 days', lines: [[$variant, 1]]);
        $method = OrderingFixture::deliveryMethod($this->connection, name: 'Punkty testowe');
        $this->connection->executeStatement("UPDATE delivery_method SET kind = 'pickup_point' WHERE id = ?", [$method]);
        $pointId = $this->point(self::POINT);
        $placed = $this->dispatch(new PlaceOrder(CartReference::guest($cart), 'jan@example.com', 'Jan Kowalski', '600100200', null, null, null, $method, 12_300, OrderingFixture::expectedOfCart($this->connection, $cart), 'key-'.$cart, billingDetails: ['type' => 'person', 'name' => 'Jan Kowalski', 'nip' => null, 'street' => 'Polna 2', 'postalCode' => '31-000', 'city' => 'Kraków'], pickupPointId: $pointId));
        self::assertInstanceOf(PlacedOrder::class, $placed);
        $this->dispatch(new MarkOrderPaid($placed->order->orderId, Uuid::v7()->toRfc4122(), 12_300, 'PLN', new \DateTimeImmutable()));
        $this->entityManager->clear();

        return [$placed->order->orderId, $pointId];
    }

    /**
     * @param array{code: string, name: string, street: string, postalCode: string, city: string, openingHours: string} $point
     */
    private function point(array $point): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('delivery_pickup_point', ['id' => $id, 'code' => $point['code'], 'name' => $point['name'], 'street' => $point['street'], 'postal_code' => $point['postalCode'], 'city' => $point['city'], 'opening_hours' => $point['openingHours']]);

        return $id;
    }

    /**
     * @param array<mixed> $order
     *
     * @return list<array<mixed>> the entries `details` of the timeline
     */
    private function detailsEntries(array $order): array
    {
        self::assertIsArray($order['timeline']);

        return array_values(array_filter($order['timeline'], static fn (mixed $entry): bool => \is_array($entry) && 'details' === ($entry['type'] ?? null)));
    }

    /**
     * @return list<object> the messages the last request sent to the outbox (the `test` kernel keeps them in memory)
     */
    private function sentEvents(): array
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        self::assertInstanceOf(InMemoryTransport::class, $outbox);

        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $outbox->getSent()));
    }

    /**
     * Forgets what the setup sent: the first request runs in the kernel of the setup.
     */
    private function clearSentEvents(): void
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        self::assertInstanceOf(InMemoryTransport::class, $outbox);
        $outbox->reset();
    }

    private function tokenOf(string $orderId): string
    {
        $token = $this->connection->fetchOne('SELECT access_token FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsString($token);

        return $token;
    }

    private function assertGuestAccess(string $orderId, string $token, int $status): void
    {
        $this->client->request('GET', '/api/v1/orders/'.$orderId, server: ['HTTP_ORDER_ACCESS_TOKEN' => $token]);
        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function change(string $orderId, array|string $body, ?string $token, string $contentType = 'application/json'): array
    {
        return $this->putJson('/api/v1/admin/orders/'.$orderId.'/details', $body, $token, $contentType);
    }
}
