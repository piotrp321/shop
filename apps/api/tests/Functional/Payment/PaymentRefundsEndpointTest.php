<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payment;

use App\Payment\Domain\PaymentRefundNotPending;
use App\Tests\Functional\Ordering\BackofficeOrderEndpointTestTrait;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Integration\Payment\StoredPaymentFixture;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The refunds of payments in the panel (docs/features/payment/spec.md, „Zwroty płatności w panelu”) on PostgreSQL
 * (shop_test, rolled back after each test): GET /api/v1/admin/payment-refunds, POST …/{paymentId}/completion and
 * GET /api/v1/admin/orders/{orderId}/payments, the roles of the voter, the conflicts and the schemas of
 * openapi-admin.json. The paging and the order of the lists are tested on their readers (PaymentRefundReadersTest),
 * the values of the parameters and of the note in the input contract (PaymentCases, PaymentTextRows), the race of two
 * completions in CompletePaymentRefundConcurrencyTest.
 */
final class PaymentRefundsEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait {
        setUp as private setUpClient;
    }
    use RequiredKeyViolationsTrait;

    private string $orderId;

    protected function setUp(): void
    {
        $this->setUpClient();
        StoredPaymentFixture::noPayments($this->connection);
        $this->orderId = BackofficeOrderFixture::order($this->connection, 'cancelled', '-2 days', '700101');
    }

    public function testSupportSeesTheRefundToDoAndMarksItDone(): void
    {
        $paymentId = $this->paymentToRefund();

        $list = $this->getJson('/api/v1/admin/payment-refunds', self::staff(['support']));
        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('PaymentRefundList', $list);
        self::assertSame(['value' => 1, 'capped' => false], $list['total']);
        self::assertIsArray($list['items']);
        self::assertSame([[$paymentId, $this->orderId, '700101', 'duplicate', null]], array_map(
            static fn (mixed $item): array => [self::at($item, 'paymentId'), self::at($item, 'orderId'), self::at($item, 'orderNumber'), self::at($item, 'refund', 'reason'), self::at($item, 'refund', 'completion')],
            $list['items'],
        ));

        $completion = $this->complete($paymentId, ['note' => ' Przelew zwrotny 2026-12-06 '], self::staff(['support'], 'ola'));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertEqualsCanonicalizing(['paymentId', 'completedAt', 'staffUsername', 'note'], array_keys($completion));
        self::assertSame([$paymentId, 'ola', 'Przelew zwrotny 2026-12-06'], [$completion['paymentId'], $completion['staffUsername'], $completion['note']]);
        self::assertIsString($completion['completedAt']);
        self::assertStringEndsWith('+00:00', $completion['completedAt']);
        self::assertSame([TestTokenFactory::STAFF_ID, 'ola', 'Przelew zwrotny 2026-12-06'], $this->connection->fetchNumeric(
            'SELECT refund_completed_by_staff_id, refund_completed_by_username, refund_note FROM payment_payment WHERE id = ?',
            [$paymentId],
        ));

        self::assertSame([], $this->getJson('/api/v1/admin/payment-refunds', self::staff(['admin']))['items']);
        $done = $this->getJson('/api/v1/admin/payment-refunds?state=completed', self::staff(['admin']));
        self::assertMatchesSchema('PaymentRefundList', $done);
        self::assertIsArray($done['items']);
        self::assertCount(1, $done['items']);
        self::assertSame($completion['completedAt'], self::at($done['items'][0], 'refund', 'completion', 'completedAt'));
    }

    public function testAnotherNotationOfTheIdCompletesTheSamePaymentWithoutANote(): void
    {
        $paymentId = $this->paymentToRefund();

        $completion = $this->complete(strtoupper($paymentId), ['note' => "\u{A0} "], self::staff(['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$paymentId, null], [$completion['paymentId'], $completion['note']]);
    }

    public function testASecondCompletionAndAPaymentWithoutARefundAreConflictsThatChangeNothing(): void
    {
        $paymentId = $this->paymentToRefund();
        $this->complete($paymentId, ['note' => 'Pierwszy'], self::staff(['support'], 'ola'));
        self::assertResponseStatusCodeSame(200);

        $this->assertRefundConflict($this->complete($paymentId, ['note' => 'Drugi'], self::staff(['admin'], 'piotr')));
        self::assertSame(['ola', 'Pierwszy'], $this->connection->fetchNumeric('SELECT refund_completed_by_username, refund_note FROM payment_payment WHERE id = ?', [$paymentId]));

        $paid = StoredPaymentFixture::payment($this->connection, $this->orderId);
        $this->assertRefundConflict($this->complete($paid, ['note' => null], self::staff(['admin'])));
        self::assertSame([null, null], $this->connection->fetchNumeric('SELECT refund_required_reason, refund_completed_at FROM payment_payment WHERE id = ?', [$paid]));
    }

    public function testAnUnknownPaymentAndAnIdThatIsNoUuidAre404(): void
    {
        $this->assertProblem(404, $this->complete(Uuid::v7()->toRfc4122(), ['note' => null], self::staff(['admin'])));
        $this->assertProblem(404, $this->complete('R-700101', ['note' => null], self::staff(['admin'])));
    }

    /**
     * @return iterable<string, array{list<string>, int, int}> the roles, the status of the refunds (list and completion) and of the payments of an order
     */
    public static function roles(): iterable
    {
        yield 'admin' => [['admin'], 200, 200];
        yield 'support' => [['support'], 200, 200];
        yield 'warehouse' => [['warehouse'], 403, 200];
        yield 'marketing' => [['marketing'], 403, 403];
        yield 'no role of the panel' => [[], 403, 403];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('roles')]
    public function testOnlyAdministratorsAndSupportHandleRefundsWhileWhoeverSeesOrdersSeesTheirPayments(array $roles, int $refunds, int $orderPayments): void
    {
        $paymentId = $this->paymentToRefund();

        $this->getJson('/api/v1/admin/payment-refunds', self::staff($roles));
        self::assertResponseStatusCodeSame($refunds);
        $this->getJson('/api/v1/admin/orders/'.$this->orderId.'/payments', self::staff($roles));
        self::assertResponseStatusCodeSame($orderPayments);

        // The voter answers before the body is read: a body that is not even JSON is still a 403.
        $this->complete($paymentId, '{"note":', self::staff($roles));
        self::assertResponseStatusCodeSame(200 === $refunds ? 400 : 403);
        self::assertNull($this->connection->fetchOne('SELECT refund_completed_at FROM payment_payment WHERE id = ?', [$paymentId]));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        $paymentId = $this->paymentToRefund();

        foreach ([null, TestTokenFactory::customer()] as $token) {
            $this->assertUnauthorized($this->getJson('/api/v1/admin/payment-refunds', $token));
            $this->assertUnauthorized($this->getJson('/api/v1/admin/orders/'.$this->orderId.'/payments', $token));
            $this->assertUnauthorized($this->complete($paymentId, ['note' => null], $token));
        }
    }

    public function testTheOmittedNoteIsOnePolishRequiredViolation(): void
    {
        $paymentId = $this->paymentToRefund();

        $problem = $this->complete($paymentId, '{}', self::staff(['admin']));

        $this->assertProblem(422, $problem);
        self::assertRequiredAt(['note'], $problem['violations'] ?? null);
        self::assertNull($this->connection->fetchOne('SELECT refund_completed_at FROM payment_payment WHERE id = ?', [$paymentId]));
    }

    public function testABodyThatIsNoJsonIsA400AndAnotherMediaTypeA415(): void
    {
        $paymentId = $this->paymentToRefund();

        $this->assertProblem(400, $this->complete($paymentId, '{"note": ', self::staff(['admin'])));
        $this->assertProblem(415, $this->complete($paymentId, 'note=x', self::staff(['admin']), 'text/plain'));
    }

    public function testThePaymentsOfAnOrderAreItsAttemptsWithTheirRefunds(): void
    {
        $failed = StoredPaymentFixture::payment($this->connection, $this->orderId, 'failed', '-3 hours');
        $paymentId = $this->paymentToRefund();

        $payments = $this->getJson('/api/v1/admin/orders/'.strtoupper($this->orderId).'/payments', self::staff(['warehouse']));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('OrderPayments', $payments);
        self::assertIsArray($payments['items']);
        self::assertSame([[$paymentId, 'succeeded', 'duplicate'], [$failed, 'failed', null]], array_map(
            static fn (mixed $payment): array => [self::at($payment, 'paymentId'), self::at($payment, 'status'), null === self::at($payment, 'refund') ? null : self::at($payment, 'refund', 'reason')],
            $payments['items'],
        ));
        self::assertSame(['items' => []], $this->getJson('/api/v1/admin/orders/'.Uuid::v7()->toRfc4122().'/payments', self::staff(['admin'])));
        $this->getJson('/api/v1/admin/orders/R-700101/payments', self::staff(['admin']));
        self::assertResponseStatusCodeSame(404);
    }

    private function paymentToRefund(): string
    {
        return StoredPaymentFixture::payment($this->connection, $this->orderId, createdAt: '-1 hour', refund: ['duplicate', new \DateTimeImmutable('-50 minutes')->format('Y-m-d H:i:sP')]);
    }

    /**
     * @param array<mixed> $problem
     */
    private function assertRefundConflict(array $problem): void
    {
        $this->assertProblem(409, $problem);
        self::assertSame(['type' => PaymentRefundNotPending::TYPE, 'title' => 'Conflict', 'status' => 409, 'detail' => 'Ta płatność nie ma zwrotu do wykonania.'], $problem);
        $properties = self::schema('PaymentRefundConflictProblem')['properties'] ?? null;
        self::assertIsArray($properties);
        $types = self::at($properties, 'type', 'enum');
        self::assertIsArray($types);
        self::assertContains(PaymentRefundNotPending::TYPE, $types);
    }

    /**
     * The value at the keys of nested arrays of a decoded body, each level asserted to be an array with the key.
     */
    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<mixed>|string $body
     *
     * @return array<mixed>
     */
    private function complete(string $paymentId, array|string $body, ?string $token, string $contentType = 'application/json'): array
    {
        return $this->postJson('/api/v1/admin/payment-refunds/'.$paymentId.'/completion', $body, $token, $contentType);
    }
}
