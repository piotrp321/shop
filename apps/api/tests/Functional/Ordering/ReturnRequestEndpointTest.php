<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\Application\CartReference;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\MarkOrderPaid;
use App\Ordering\Application\Command\PlacedOrder;
use App\Ordering\Application\Command\PlaceOrder;
use App\Ordering\Domain\ComplaintAnswerDeadline;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\StaffTransition;
use App\Tests\Integration\Cart\CartFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\PickingPlans;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The requests of customers and guests and their decision by staff (docs/features/post-sale/spec.md, R1–R8): the
 * access to the order, the window, the key, the rate limit of the routes of the shop, the list and the detail of the
 * panel, the acceptance through the registration of a return and the rejection. On shop_test, rolled back after each
 * test.
 */
final class ReturnRequestEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string OTHER_CUSTOMER = '0b0f6c0e-2f43-4c8a-9d4e-7a1b2c3d4e5f';
    private const string UNKNOWN_ORDER = '0199a0b0-0000-7000-8000-000000000999';
    private const string NOT_FOUND = 'Zamówienie nie istnieje.';
    private const string KEY_REUSED = 'tag:piotrp321.github.io,2026:shop/problems/idempotency-key-reused';
    private const string WINDOW_CLOSED = 'tag:piotrp321.github.io,2026:shop/problems/return-request-window-closed';
    private const string DECIDED = 'tag:piotrp321.github.io,2026:shop/problems/return-request-decided';
    /** The limit of `when@test` (config/packages/rate_limiter.yaml). */
    private const int LIMIT = 5;

    public function testAGuestSubmitsAReturnOfADeliveredOrderAndARepetitionGivesTheSameRequest(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $body = ['kind' => 'withdrawal', 'reason' => null, 'description' => "Za małe.\nProszę o zwrot.", 'lines' => [['variantId' => $variant, 'quantity' => 1]]];

        $request = $this->guestSubmit($orderId, $token, $body, 'request-1');

        self::assertResponseStatusCodeSame(201);
        $this->assertPrivateAndNotStored();
        self::assertSame('withdrawal', $request['kind']);
        self::assertNull($request['reason']);
        self::assertSame("Za małe.\nProszę o zwrot.", $request['description']);
        self::assertSame([['variantId' => $variant, 'quantity' => 1]], $request['lines']);
        self::assertSame('submitted', $request['status']);
        self::assertUtc($request['submittedAt']);
        self::assertNull($request['decidedAt']);
        self::assertSame(['id', 'number', 'kind', 'reason', 'description', 'lines', 'status', 'submittedAt', 'decidedAt', 'rejectionReason'], array_keys($request));
        self::assertSame(1, $this->requests($orderId));
        self::assertSame(4, $this->scalarInt('SELECT version FROM ordering_order WHERE id = ?', [$orderId]), 'the order stays as it was');

        self::assertSame($request, $this->guestSubmit($orderId, $token, $body, 'request-1'));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$request['number']], $this->connection->fetchFirstColumn("SELECT label FROM backoffice_notification WHERE type = 'return_request_submitted' AND subject_id = ?", [$request['id']]), 'the staff are told once, with the order number');

        $problem = $this->guestSubmit($orderId, $token, ['description' => 'Inny opis.'] + $body, 'request-1');
        $this->assertShopConflict(self::KEY_REUSED, 'Ten klucz żądania był już użyty dla innego zgłoszenia.', $problem);
        self::assertSame(1, $this->requests($orderId));
    }

    public function testACustomerSubmitsAComplaintOfTheirOrderOnly(): void
    {
        [$orderId, $variant] = $this->deliveredCustomerOrder();
        $body = ['kind' => 'complaint', 'reason' => 'defective', 'description' => 'Podeszwa odkleiła się po tygodniu.', 'lines' => [['variantId' => $variant, 'quantity' => 2]]];

        $this->customerSubmit($orderId, $body, TestTokenFactory::customer(['sub' => self::OTHER_CUSTOMER]));
        $this->assertNotFound();
        $request = $this->customerSubmit($orderId, $body, TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('defective', $request['reason']);
        self::assertSame([['variantId' => $variant, 'quantity' => 2]], $request['lines']);
        self::assertIsString($request['id']);
        $detail = $this->getJson('/api/v1/admin/return-requests/'.$request['id'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        // The rule and its days off are ComplaintAnswerDeadlineTest; here the detail and the list give its result.
        $lastDay = ComplaintAnswerDeadline::lastDayOf(ReturnRequestKind::Complaint, new \DateTimeImmutable())?->format('Y-m-d');
        self::assertSame([$lastDay, false], [$detail['answerDueOn'], $detail['answerOverdue']], 'art. 7a: 14 days from the day of the submission');
        $listed = $this->getJson('/api/v1/admin/return-requests?kind=complaint', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($listed['items']);
        self::assertSame([[$lastDay, false]], array_map(static fn (mixed $item): array => \is_array($item) ? [$item['answerDueOn'], $item['answerOverdue']] : [], $listed['items']));
        // The requests of the account on its card: a request of a guest order is not one of them.
        [$guestOrderId, $guestToken, $guestVariant] = $this->deliveredGuestOrder();
        $this->guestSubmit($guestOrderId, $guestToken, self::withdrawal($guestVariant), 'request-guest');
        $ofCustomer = $this->getJson('/api/v1/admin/return-requests?customerId='.TestTokenFactory::CUSTOMER_ID, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($ofCustomer['items']);
        self::assertSame([$request['id']], array_column($ofCustomer['items'], 'id'));
        self::assertSame([], $this->getJson('/api/v1/admin/return-requests?customerId='.self::OTHER_CUSTOMER, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['items']);
        self::assertSame(['customerId'], $this->violationPaths(400, $this->getJson('/api/v1/admin/return-requests?customerId=%00', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function unreachableGuestOrders(): iterable
    {
        yield 'unknown order' => [self::UNKNOWN_ORDER, 'token'];
        yield 'no UUID' => ['R-100001', 'token'];
        yield 'no token' => ['', null];
        yield 'wrong token' => ['', 'wrong-token'];
    }

    #[DataProvider('unreachableGuestOrders')]
    public function testAGuestReachesOnlyTheOrderOfTheirToken(string $orderId, ?string $token): void
    {
        [$deliveredId, , $variant] = $this->deliveredGuestOrder();

        $this->guestSubmit('' === $orderId ? $deliveredId : $orderId, $token, self::withdrawal($variant), 'request-1');

        $this->assertNotFound();
        self::assertSame(0, $this->requests($deliveredId));
    }

    public function testAGuestCannotReachAnOrderOfACustomerNorACustomerAGuestOrder(): void
    {
        [$customerOrder, $variant] = $this->deliveredCustomerOrder();
        [$guestOrder, $token, $guestVariant] = $this->deliveredGuestOrder();

        $this->guestSubmit($customerOrder, $token, self::withdrawal($variant), 'request-1');
        $this->assertNotFound();
        $this->customerSubmit($guestOrder, self::withdrawal($guestVariant), TestTokenFactory::customer());
        $this->assertNotFound();
        $this->customerSubmit($customerOrder, self::withdrawal($variant), null);
        $this->assertUnauthorized($this->decoded());
    }

    public function testAnOrderNotDeliveredOrOverTheWindowIsAConflict(): void
    {
        [$paidId, $token, $variant] = $this->guestOrder();
        $this->assertShopConflict(self::WINDOW_CLOSED, 'Zgłoszenie można złożyć dopiero po dostarczeniu zamówienia.', $this->guestSubmit($paidId, $token, self::withdrawal($variant), 'request-1'));

        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $this->connection->executeStatement("UPDATE ordering_order SET delivered_at = delivered_at - INTERVAL '20 days' WHERE id = ?", [$orderId]);

        $problem = $this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-1');

        $this->assertShopConflict(self::WINDOW_CLOSED, 'Minęło 14 dni od dostarczenia zamówienia: zwrotu nie można już zgłosić. Możesz zgłosić reklamację.', $problem);
        $this->guestSubmit($orderId, $token, ['kind' => 'complaint', 'reason' => 'damaged', 'description' => 'Pęknięta podeszwa buta.', 'lines' => [['variantId' => $variant, 'quantity' => 1]]], 'request-2');
        self::assertResponseStatusCodeSame(201, 'a complaint has 24 months');
        self::assertSame(1, $this->requests($orderId));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidBodies(): iterable
    {
        $line = ['variantId' => '{variant}', 'quantity' => 1];
        yield 'no kind' => [['lines' => [$line]], 'kind'];
        yield 'unknown kind' => [['kind' => 'exchange', 'lines' => [$line]], 'kind'];
        yield 'a reason of a complaint for a return' => [['kind' => 'withdrawal', 'reason' => 'defective', 'lines' => [$line]], 'reason'];
        yield 'a complaint without a reason' => [['kind' => 'complaint', 'description' => 'Pęknięta podeszwa buta.', 'lines' => [$line]], 'reason'];
        yield 'a complaint with a short description' => [['kind' => 'complaint', 'reason' => 'damaged', 'description' => 'Zepsute', 'lines' => [$line]], 'description'];
        yield 'a description that is no text' => [['kind' => 'withdrawal', 'description' => 12, 'lines' => [$line]], 'description'];
        yield 'a description with a tab' => [['kind' => 'withdrawal', 'description' => "Za\tmałe", 'lines' => [$line]], 'description'];
        yield 'no lines' => [['kind' => 'withdrawal'], 'lines'];
        yield 'empty lines' => [['kind' => 'withdrawal', 'lines' => []], 'lines'];
        yield 'a variant of another order' => [['kind' => 'withdrawal', 'lines' => [['variantId' => '0199a0b0-0000-7000-8000-000000000123', 'quantity' => 1]]], 'lines[0].variantId'];
        yield 'more pieces than ordered' => [['kind' => 'withdrawal', 'lines' => [['variantId' => '{variant}', 'quantity' => 3]]], 'lines[0].quantity'];
        yield 'a quantity that is no integer' => [['kind' => 'withdrawal', 'lines' => [['variantId' => '{variant}', 'quantity' => '1']]], 'lines[0].quantity'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsA422AtItsFieldAndStoresNothing(array $body, string $path): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $body = json_decode(str_replace('{variant}', $variant, json_encode($body, \JSON_THROW_ON_ERROR)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        $problem = $this->guestSubmit($orderId, $token, $body, 'request-1');

        self::assertContains($path, $this->violationPaths(422, $problem));
        self::assertSame(0, $this->requests($orderId));
    }

    public function testTheKeyIsRequired(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();

        $problem = $this->guestSubmit($orderId, $token, self::withdrawal($variant), null);

        self::assertSame(['Idempotency-Key'], $this->violationPaths(400, $problem));
    }

    public function testAGuestOverTheLimitIsRefusedBeforeTheOrderIsLookedUpAndAnotherAddressPasses(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.1');
        for ($attempt = 1; $attempt <= self::LIMIT; ++$attempt) {
            $this->guestSubmit(self::UNKNOWN_ORDER, 'token', self::withdrawal($variant), 'request-'.$attempt);
            self::assertResponseStatusCodeSame(404);
        }

        $this->assertTooManyRequests($this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-over'));
        self::assertSame(0, $this->requests($orderId));

        // Another route of the same limit with a customer: a key of its own.
        $this->customerSubmit(self::UNKNOWN_ORDER, self::withdrawal($variant), TestTokenFactory::customer(['sub' => '198.51.100.1']));
        self::assertResponseStatusCodeSame(404);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.2');
        $this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-over');
        self::assertResponseStatusCodeSame(201, 'the refused request used nothing');
    }

    public function testACustomerOverTheLimitIsCountedByTheAccountWhateverTheAddress(): void
    {
        $customer = TestTokenFactory::customer();
        for ($attempt = 1; $attempt <= self::LIMIT; ++$attempt) {
            $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.'.$attempt);
            $this->customerSubmit(self::UNKNOWN_ORDER, self::withdrawal(self::UNKNOWN_ORDER), $customer);
            self::assertResponseStatusCodeSame(404);
        }

        $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.100');
        $this->assertTooManyRequests($this->customerSubmit(self::UNKNOWN_ORDER, self::withdrawal(self::UNKNOWN_ORDER), $customer));
        $this->customerSubmit(self::UNKNOWN_ORDER, self::withdrawal(self::UNKNOWN_ORDER), TestTokenFactory::customer(['sub' => self::OTHER_CUSTOMER]));
        self::assertResponseStatusCodeSame(404, 'another customer is not limited');
    }

    public function testStaffSeeTheListAndTheDetailWithTheQuoteOfTheRequest(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $submitted = $this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-1');
        self::assertIsString($submitted['id']);

        $list = $this->getJson('/api/v1/admin/return-requests', self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseIsSuccessful();
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeReturnRequestList', $list);
        self::assertIsArray($list['items']);
        self::assertSame([$submitted['id']], array_column($list['items'], 'id'));
        self::assertSame([1], array_column($list['items'], 'pieces'));
        self::assertIsArray($list['items'][0]);
        self::assertSame(1, $list['items'][0]['lines']);
        $firstLine = $list['items'][0]['firstLine'];
        self::assertIsArray($firstLine);
        self::assertSame($variant, $firstLine['variantId']);
        self::assertIsString($firstLine['productName']);
        self::assertNotSame('', $firstLine['productName']);
        self::assertNull($list['items'][0]['answerDueOn'], 'a withdrawal has no term of answer');
        self::assertFalse($list['items'][0]['answerOverdue']);
        self::assertNull($list['items'][0]['refundAmount']);
        $number = $list['items'][0]['number'];
        $orderNumber = $list['items'][0]['orderNumber'];
        self::assertIsString($number);
        self::assertIsString($orderNumber);
        foreach ([$number, strtolower($orderNumber), ' '.$orderNumber.' '] as $q) {
            $found = $this->getJson('/api/v1/admin/return-requests?q='.rawurlencode($q), self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items'];
            self::assertIsArray($found);
            self::assertSame([$submitted['id']], array_column($found, 'id'), $q);
        }
        self::assertSame([], $this->getJson('/api/v1/admin/return-requests?q='.rawurlencode($orderNumber.'/2'), self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items'], 'another request of the order');
        self::assertSame([], $this->getJson('/api/v1/admin/return-requests?status=accepted&q='.rawurlencode($orderNumber), self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items']);
        self::assertSame([], $this->getJson('/api/v1/admin/return-requests?status=rejected', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['items']);
        self::assertSame(['status'], $this->violationPaths(400, $this->getJson('/api/v1/admin/return-requests?status=open', self::staff([DefaultStaffRoles::ADMINISTRATOR]))));

        $detail = $this->getJson('/api/v1/admin/return-requests/'.$submitted['id'], self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseIsSuccessful();
        self::assertMatchesSchema('BackofficeReturnRequest', $detail);
        self::assertSame($orderId, $detail['orderId']);
        self::assertSame('delivered', $detail['orderStatus']);
        self::assertSame(1, $detail['version']);
        self::assertSame(12_300, $detail['quoteAmount'], 'the quote of one of two pieces of a free delivery');
        self::assertFalse($detail['canDecide'], 'the warehouse does not decide');
        self::assertTrue($this->getJson('/api/v1/admin/return-requests/'.$submitted['id'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))['canDecide']);

        $this->getJson('/api/v1/admin/return-requests/'.self::UNKNOWN_ORDER, self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(404);
        $this->getJson('/api/v1/admin/return-requests/not-a-uuid', self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(404);
        $this->getJson('/api/v1/admin/return-requests', self::staff([DefaultStaffRoles::MARKETING]));
        self::assertResponseStatusCodeSame(403);
        $this->getJson('/api/v1/admin/return-requests', TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(401);
    }

    public function testAcceptingRegistersAReturnOfTheAcceptedPieces(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $submitted = $this->guestSubmit($orderId, $token, ['kind' => 'withdrawal', 'lines' => [['variantId' => $variant, 'quantity' => 2]]], 'request-1');
        self::assertIsString($submitted['id']);

        $acceptance = ['version' => 1, 'note' => 'Przyjęte', 'lines' => [['variantId' => $variant, 'quantity' => 1]]];
        foreach ([DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::MARKETING] as $role) {
            $this->decide($submitted, 'acceptance', $acceptance, self::staff([$role]));
            self::assertResponseStatusCodeSame(403, $role.' does not accept');
        }
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM ordering_order_return WHERE order_id = ?', [$orderId]), 'a refused acceptance registers no return');
        $accepted = $this->decide($submitted, 'acceptance', $acceptance, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE], 'ewa'));

        self::assertResponseIsSuccessful();
        self::assertSame('accepted', $accepted['status']);
        self::assertSame(2, $accepted['version']);
        self::assertSame(['staffId' => TestTokenFactory::STAFF_ID, 'username' => 'ewa'], $accepted['decidedBy']);
        self::assertFalse($accepted['canDecide']);
        self::assertIsString($accepted['returnId']);
        $order = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsArray($order['returns']);
        self::assertCount(1, $order['returns']);
        self::assertIsArray($order['returns'][0]);
        self::assertSame($accepted['returnId'], $order['returns'][0]['returnId']);
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM ordering_order_return WHERE order_id = ? AND request_id = ?', [$orderId, $submitted['id']]));
        self::assertSame('delivered', $order['status'], 'one of two pieces returned');

        $listed = $this->getJson('/api/v1/admin/return-requests?status=accepted', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertMatchesSchema('BackofficeReturnRequestList', $listed);
        self::assertIsArray($listed['items']);
        self::assertIsArray($listed['items'][0]);
        self::assertIsInt($listed['items'][0]['refundAmount']);
        self::assertIsArray($order['returns'][0]['refund']);
        self::assertSame($order['returns'][0]['refund']['amount'], $listed['items'][0]['refundAmount'], 'the refund of the return of the request');
        self::assertIsString($listed['items'][0]['decidedAt']);

        $this->assertConflict(self::DECIDED, 'To zgłoszenie zostało już rozpatrzone.', $this->decide($submitted, 'rejection', ['version' => 2, 'reason' => 'Za późno'], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    public function testRejectingKeepsTheOrderAndFreesThePieces(): void
    {
        [$orderId, $token, $variant] = $this->deliveredGuestOrder();
        $submitted = $this->guestSubmit($orderId, $token, ['kind' => 'withdrawal', 'lines' => [['variantId' => $variant, 'quantity' => 2]]], 'request-1');
        self::assertIsString($submitted['id']);
        $this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-2');
        self::assertContains('lines[0].quantity', $this->violationPaths(422, $this->decoded()), 'the pieces are held by the open request');
        self::assertSame(0, $this->returnableInThePanel($orderId), 'the panel may not return the pieces of the open request');
        $this->postJson('/api/v1/admin/orders/'.$orderId.'/status-changes', ['transition' => 'return', 'version' => 4, 'note' => 'Paczka wróciła', 'trackingNumber' => null, 'picking' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]], self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertSame(['lines[0].quantity'], $this->violationPaths(422, $this->decoded()));

        $this->assertConflict('about:blank', 'Zgłoszenie zostało w międzyczasie zmienione. Odśwież widok.', $this->decide($submitted, 'rejection', ['version' => 2, 'reason' => 'Ślady używania'], self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        self::assertSame(['reason'], $this->violationPaths(422, $this->decide($submitted, 'rejection', ['version' => 1, 'reason' => "\u{00A0}"], self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        $this->decide($submitted, 'rejection', ['version' => 1, 'reason' => 'Ślady używania'], self::staff([DefaultStaffRoles::WAREHOUSE]));
        self::assertResponseStatusCodeSame(403);
        $rejected = $this->decide($submitted, 'rejection', ['version' => 1, 'reason' => ' Ślady używania '], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseIsSuccessful();
        self::assertSame('rejected', $rejected['status']);
        self::assertSame('Ślady używania', $rejected['rejectionReason']);
        self::assertNull($rejected['returnId']);
        self::assertSame(4, $this->scalarInt('SELECT version FROM ordering_order WHERE id = ?', [$orderId]));
        self::assertSame(2, $this->returnableInThePanel($orderId));
        $this->guestSubmit($orderId, $token, self::withdrawal($variant), 'request-2');
        self::assertResponseStatusCodeSame(201, 'a rejected request frees its pieces');
    }

    private function returnableInThePanel(string $orderId): int
    {
        $order = $this->getJson('/api/v1/admin/orders/'.$orderId, self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsArray($order['lines']);
        self::assertIsArray($order['lines'][0]);
        self::assertIsInt($order['lines'][0]['returnableQuantity']);

        return $order['lines'][0]['returnableQuantity'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function withdrawal(string $variant): array
    {
        return ['kind' => 'withdrawal', 'reason' => null, 'description' => null, 'lines' => [['variantId' => $variant, 'quantity' => 1]]];
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function guestSubmit(string $orderId, ?string $token, array $body, ?string $key): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_ORDER_ACCESS_TOKEN'] = $token;
        }
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request('POST', '/api/v1/orders/'.$orderId.'/return-requests', server: $server, content: json_encode($body, \JSON_THROW_ON_ERROR));
        $this->entityManager->clear();

        return $this->decoded();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function customerSubmit(string $orderId, array $body, ?string $bearer): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'request-'.Uuid::v7()->toRfc4122()];
        if (null !== $bearer) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
        }
        $this->client->request('POST', '/api/v1/me/orders/'.$orderId.'/return-requests', server: $server, content: json_encode($body, \JSON_THROW_ON_ERROR));
        $this->entityManager->clear();

        return $this->decoded();
    }

    /**
     * @param array<mixed>         $request
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function decide(array $request, string $decision, array $body, string $token): array
    {
        self::assertIsString($request['id'] ?? null);

        return $this->postJson('/api/v1/admin/return-requests/'.$request['id'].'/'.$decision, $body, $token);
    }

    private function requests(string $orderId): int
    {
        return $this->scalarInt('SELECT COUNT(*) FROM ordering_return_request WHERE order_id = ?', [$orderId]);
    }

    private function assertNotFound(): void
    {
        $problem = $this->decoded();
        $this->assertProblem(404, $problem);
        self::assertSame(self::NOT_FOUND, $problem['detail'] ?? null);
    }

    /**
     * @param array<mixed> $problem
     */
    private function assertShopConflict(string $type, string $detail, array $problem): void
    {
        $this->assertProblem(409, $problem);
        self::assertSame(['type' => $type, 'title' => 'Conflict', 'status' => 409, 'detail' => $detail], $problem);
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        $enum = $spec;
        foreach (['components', 'schemas', 'ReturnRequestConflictProblem', 'properties', 'type', 'enum'] as $key) {
            self::assertIsArray($enum);
            self::assertArrayHasKey($key, $enum);
            $enum = $enum[$key];
        }
        self::assertIsArray($enum);
        self::assertContains($type, $enum);
    }

    /**
     * @param array<mixed> $problem
     */
    private function assertTooManyRequests(array $problem): void
    {
        $this->assertProblem(429, $problem);
        self::assertSame('Zbyt wiele prób. Spróbuj ponownie za kilka minut.', $problem['detail'] ?? null);
        self::assertMatchesRegularExpression('/^[1-9][0-9]*$/D', (string) $this->response()->headers->get('Retry-After'));
    }

    /**
     * A paid guest order of 2 units of a variant (free delivery): version 2.
     *
     * @return array{string, string, string} the id of the order, its access token and the variant
     */
    private function guestOrder(): array
    {
        [$variant] = OrderingFixture::variant($this->connection, 10_000, 5);
        $cart = CartFixture::cart($this->connection, expiresAt: '+3 days', lines: [[$variant, 2]]);
        $placed = $this->dispatch(new PlaceOrder(CartReference::guest($cart), 'jan@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($this->connection), 2 * 12_300, OrderingFixture::expectedOfCart($this->connection, $cart), 'key-'.$cart));
        self::assertInstanceOf(PlacedOrder::class, $placed);
        self::assertIsString($placed->order->accessToken);
        $this->pay($placed->order->orderId);

        return [$placed->order->orderId, $placed->order->accessToken, $variant];
    }

    /**
     * @return array{string, string, string} a guest order delivered now (version 4), its access token and the variant
     */
    private function deliveredGuestOrder(): array
    {
        [$orderId, $token, $variant] = $this->guestOrder();
        $this->deliver($orderId);

        return [$orderId, $token, $variant];
    }

    /**
     * @return array{string, string} an order of the customer of TestTokenFactory delivered now and the variant
     */
    private function deliveredCustomerOrder(): array
    {
        [$variant] = OrderingFixture::variant($this->connection, 10_000, 5);
        CartFixture::cart($this->connection, customerId: TestTokenFactory::CUSTOMER_ID, lines: [[$variant, 2]]);
        $placed = $this->dispatch(new PlaceOrder(CartReference::customer(TestTokenFactory::CUSTOMER_ID), 'jan.kowalski@example.com', 'Jan Kowalski', '600100200', 'Długa 1', '00-950', 'Warszawa', OrderingFixture::freeDeliveryMethod($this->connection), 2 * 12_300, OrderingFixture::expectedOfCustomerCart($this->connection, TestTokenFactory::CUSTOMER_ID), 'key-'.Uuid::v7()->toRfc4122()));
        self::assertInstanceOf(PlacedOrder::class, $placed);
        $this->pay($placed->order->orderId);
        $this->deliver($placed->order->orderId);

        return [$placed->order->orderId, $variant];
    }

    private function pay(string $orderId): void
    {
        $this->dispatch(new MarkOrderPaid($orderId, Uuid::v7()->toRfc4122(), 2 * 12_300, 'PLN', new \DateTimeImmutable()));
        $this->entityManager->clear();
    }

    private function deliver(string $orderId): void
    {
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Ship, 2, null, 'kc-staff-1', 'anna', null, PickingPlans::of(self::getContainer(), $orderId)));
        $this->dispatch(new ChangeOrderStatus($orderId, StaffTransition::Deliver, 3, null, 'kc-staff-1', 'anna'));
        $this->entityManager->clear();
    }
}
