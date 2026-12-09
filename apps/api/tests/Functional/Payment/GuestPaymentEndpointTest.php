<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payment;

use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * POST /api/v1/orders/{orderId}/payments and GET /api/v1/orders/{orderId}/payment: a guest starts and reads the
 * payment of an order with its access token, against the simulator in the same process.
 */
final class GuestPaymentEndpointTest extends WebTestCase
{
    use Factories;
    use PaymentEndpointTestTrait;

    public function testAGuestStartsAPaymentAtDemoTransfer(): void
    {
        $order = $this->guestOrder();

        $payment = $this->startPayment(self::startPath($order), accessToken: $order['accessToken']);

        self::assertResponseStatusCodeSame(201);
        $this->assertNoStore();
        $transaction = $this->transaction($this->assertStarted($payment, 'demo-transfer'));
        self::assertSame('demo-transfer', $transaction['provider']);
        self::assertSame($order['number'], $transaction['reference']);
        self::assertSame(self::GROSS, $transaction['amount']);
        self::assertSame('open', $transaction['status']);
        self::assertSame(rtrim((string) getenv('STORE_URL'), '/').'/checkout/confirmation', $transaction['return_url'], 'the API builds the address of the return');
        self::assertSame(
            $this->connection->fetchOne('SELECT payment_deadline FROM ordering_order WHERE id = ?', [$order['orderId']]),
            $transaction['expires_at'],
            'the session expires at the deadline of the order',
        );
        self::assertSame(1, $this->payments());
    }

    public function testAnotherNotationOfTheOrderIdStartsThePaymentOfTheSameOrder(): void
    {
        $order = $this->guestOrder();

        foreach (InputValues::equivalentUuidForms($order['orderId']) as [$notation]) {
            $payment = $this->startPayment('/api/v1/orders/'.$notation.'/payments', accessToken: $order['accessToken']);

            self::assertResponseStatusCodeSame(201);
            $this->assertStarted($payment, 'demo-transfer');
            self::assertSame(1, $this->payments());
        }
    }

    public function testARepeatAnswers200WithTheSamePayment(): void
    {
        $order = $this->guestOrder();
        $first = $this->startPayment(self::startPath($order), accessToken: $order['accessToken']);

        $repeated = $this->startPayment(self::startPath($order), accessToken: $order['accessToken']);

        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertSame($first, $repeated);
        self::assertSame(1, $this->payments());
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM payment_simulator_transaction'), 'no second session');
    }

    public function testEveryCaseWithoutAccessIsNotFound(): void
    {
        $order = $this->guestOrder();
        $customerOrder = $this->customerOrder();

        $this->assertOrderNotFound($this->startPayment('/api/v1/orders/0192f0c4-7c1a-7c4e-9a6e-0000000000ff/payments', accessToken: $order['accessToken']));
        $this->assertOrderNotFound($this->startPayment('/api/v1/orders/R-100001/payments', accessToken: $order['accessToken']));
        foreach (InputValues::uuidsOutsideTheVersions() as [$uuid]) {
            $this->assertOrderNotFound($this->startPayment('/api/v1/orders/'.$uuid.'/payments', accessToken: $order['accessToken']));
        }
        $this->assertOrderNotFound($this->startPayment(self::startPath($order)));
        $this->assertOrderNotFound($this->startPayment(self::startPath($order), accessToken: 'wrong'));
        $this->assertOrderNotFound($this->startPayment(self::startPath($customerOrder), accessToken: $order['accessToken']));
        $this->assertOrderNotFound($this->startPayment(self::startPath($order), bearer: TestTokenFactory::customer()));

        self::assertSame(0, $this->payments());
    }

    /**
     * The store chooses the endpoint by its cookie: a guest who logged in after placing the order still pays it here.
     */
    public function testASessionChangesNothingForTheOrderOfAGuest(): void
    {
        $order = $this->guestOrder();

        $this->assertStarted($this->startPayment(self::startPath($order), accessToken: $order['accessToken'], bearer: TestTokenFactory::customer()), 'demo-transfer');
        self::assertResponseStatusCodeSame(201);
    }

    public function testAnInvalidTokenOfASessionIsUnauthorized(): void
    {
        $order = $this->guestOrder();

        $this->assertProblem(401, null, $this->startPayment(self::startPath($order), accessToken: $order['accessToken'], bearer: 'not-a-jwt'));
        $this->assertProblem(401, null, $this->readStatus(self::statusPath($order), $order['accessToken'], 'not-a-jwt'));
        self::assertSame(0, $this->payments());
    }

    public function testAPaidOrderIsAConflict(): void
    {
        $order = $this->guestOrder();
        $this->markOrderPaid($order['orderId']);

        $this->assertPaymentConflict('order-already-paid', 'Zamówienie jest już opłacone.', $this->startPayment(self::startPath($order), accessToken: $order['accessToken']));

        self::assertSame(0, $this->payments());
    }

    /**
     * @return iterable<string, array{array<mixed>|string, string}>
     */
    public static function invalidProviders(): iterable
    {
        yield 'an empty body' => ['', 'Wybierz sposób płatności.'];
        yield 'no provider' => [[], 'Wybierz sposób płatności.'];
        yield 'empty' => [['provider' => ''], 'Wybierz sposób płatności.'];
        yield 'unknown' => [['provider' => 'paypal'], 'Nieznany sposób płatności.'];
        yield 'in upper case' => [['provider' => 'DEMO-CARD'], 'Nieznany sposób płatności.'];
        yield 'a number' => [['provider' => 5], 'Nieznany sposób płatności.'];
    }

    /**
     * @param array<mixed>|string $body
     */
    #[DataProvider('invalidProviders')]
    public function testAMissingOrUnknownProviderIsInvalid(array|string $body, string $title): void
    {
        $order = $this->guestOrder();

        $this->assertViolations([['provider', $title]], $this->startPayment(self::startPath($order), $body, accessToken: $order['accessToken']));
        self::assertSame(0, $this->payments());
    }

    public function testAProviderThatCannotCancelThePendingPaymentIsUnavailableAndNothingChanges(): void
    {
        $order = $this->guestOrder();
        $first = $this->startPayment(self::startPath($order), accessToken: $order['accessToken']);
        self::assertIsString($first['paymentId']);
        $this->forgetSessionAtTheSimulator($first['paymentId']);

        $this->assertUnavailable($this->startPayment(self::startPath($order), key: 'second', accessToken: $order['accessToken']));

        self::assertSame('pending', $this->paymentStatus($first['paymentId']));
        self::assertSame(1, $this->payments());
    }

    public function testTheStatusOfAnOrderWithoutAPayment(): void
    {
        $order = $this->guestOrder();

        $status = $this->readStatus(self::statusPath($order), $order['accessToken']);

        self::assertResponseStatusCodeSame(200);
        $this->assertNoStore();
        self::assertMatchesSchema('PaymentStatusView', $status);
        self::assertSame($order['number'], $status['orderNumber']);
        self::assertSame('new', $status['orderStatus']);
        self::assertSame(self::GROSS, $status['totalGross']);
        self::assertSame('PLN', $status['currency']);
        self::assertTrue($status['canStartPayment']);
        self::assertNull($status['latestPayment']);
        self::assertIsString($status['paymentDeadline']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D', $status['paymentDeadline'], 'RFC 3339 in UTC');
    }

    public function testTheStatusWithoutAccessIsNotFound(): void
    {
        $order = $this->guestOrder();
        $customerOrder = $this->customerOrder();

        $this->assertOrderNotFound($this->readStatus(self::statusPath($order)));
        $this->assertOrderNotFound($this->readStatus(self::statusPath($order), 'wrong'));
        $this->assertOrderNotFound($this->readStatus('/api/v1/orders/0192f0c4-7c1a-7c4e-9a6e-0000000000ff/payment', $order['accessToken']));
        $this->assertOrderNotFound($this->readStatus('/api/v1/orders/not-a-uuid/payment', $order['accessToken']));
        foreach (InputValues::uuidsOutsideTheVersions() as [$uuid]) {
            $this->assertOrderNotFound($this->readStatus('/api/v1/orders/'.$uuid.'/payment', $order['accessToken']));
        }
        $this->assertOrderNotFound($this->readStatus(self::statusPath($customerOrder), $order['accessToken']));
    }

    public function testTheProvidersAreListedWithoutAToken(): void
    {
        $providers = $this->readStatus('/api/v1/payment-providers');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Cache-Control', 'max-age=300, public');
        self::assertSame([
            ['code' => 'demo-transfer', 'name' => 'Szybki przelew (demo)'],
            ['code' => 'demo-card', 'name' => 'Karta płatnicza (demo)'],
        ], $providers);
        foreach ($providers as $provider) {
            self::assertMatchesSchema('PaymentProvider', $provider);
        }
    }

    /**
     * @param array{orderId: string} $order
     */
    private static function startPath(array $order): string
    {
        return '/api/v1/orders/'.$order['orderId'].'/payments';
    }

    /**
     * @param array{orderId: string} $order
     */
    private static function statusPath(array $order): string
    {
        return '/api/v1/orders/'.$order['orderId'].'/payment';
    }
}
