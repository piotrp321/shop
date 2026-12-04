<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payment;

use App\Payment\Application\Command\StartedPayment;
use App\Payment\Application\Command\StartPayment;
use App\Payment\Application\PaymentAccess;
use App\Payment\Domain\PaymentInProgress;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * StartPayment on command.bus against the simulator, called in the process and in the same transaction (no HTTP: a
 * call through app.payment_http_client fails the test): a start opens a session, a second start cancels the pending
 * one at the simulator, a session rejected there fails its payment, and a session already paid there stops a new
 * start with PaymentInProgress.
 */
final class StartPaymentWithSimulatorTest extends KernelTestCase
{
    private Connection $connection;
    private MessageBusInterface $commandBus;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $commandBus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertInstanceOf(MessageBusInterface::class, $commandBus);
        $this->connection = $connection;
        $this->commandBus = $commandBus;
        self::getContainer()->set('app.payment_http_client', new MockHttpClient(static function (string $method, string $url): never {
            self::fail(\sprintf('The shop called the simulator over HTTP: %s %s', $method, $url));
        }));
    }

    public function testAStartOpensASessionAtTheSimulator(): void
    {
        [$orderId, $token, $number] = $this->order();

        $started = $this->start($orderId, $token, 'demo-card', 'first');

        $session = $this->sessionOf($started);
        self::assertSame(['demo-card', $number, PaymentFixture::GROSS, 'open'], [$session['provider'], $session['reference'], $session['amount'], $session['status']]);
        self::assertSame($this->connection->fetchOne('SELECT payment_deadline FROM ordering_order WHERE id = ?', [$orderId]), $session['expires_at']);
        self::assertSame(self::pageUrl('demo-card', $session['id']), $started->payment->redirectUrl);
        self::assertSame([self::returnUrl(), self::returnUrl(), null], [$session['success_url'], $session['cancel_url'], $session['return_url']]);
    }

    public function testAStartOpensATransferAtTheSimulator(): void
    {
        [$orderId, $token, $number] = $this->order();

        $started = $this->start($orderId, $token, 'demo-transfer', 'first');

        $session = $this->sessionOf($started);
        self::assertSame(['demo-transfer', $number, PaymentFixture::GROSS, 'open'], [$session['provider'], $session['reference'], $session['amount'], $session['status']]);
        self::assertSame(self::pageUrl('demo-transfer', $session['id']), $started->payment->redirectUrl);
        self::assertSame([self::returnUrl(), null], [$session['return_url'], $session['success_url']]);
    }

    public function testASessionRejectedAtTheSimulatorFailsItsPaymentAndANewStartGoesOn(): void
    {
        [$orderId, $token] = $this->order();
        $first = $this->start($orderId, $token, 'demo-card', 'first');
        $this->connection->executeStatement("UPDATE payment_simulator_transaction SET status = 'rejected', decided_at = now() WHERE id = ?", [$this->sessionOf($first)['id']]);

        $second = $this->start($orderId, $token, 'demo-card', 'second');

        self::assertSame('failed', $this->connection->fetchOne('SELECT status FROM payment_payment WHERE id = ?', [$first->payment->paymentId]));
        self::assertSame('rejected', $this->sessionOf($first)['status']);
        self::assertSame('open', $this->sessionOf($second)['status']);
    }

    public function testASecondStartCancelsThePendingSession(): void
    {
        [$orderId, $token] = $this->order();
        $first = $this->start($orderId, $token, 'demo-transfer', 'first');

        $second = $this->start($orderId, $token, 'demo-transfer', 'second');

        self::assertSame('cancelled', $this->sessionOf($first)['status']);
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM payment_payment WHERE id = ?', [$first->payment->paymentId]));
        self::assertSame('open', $this->sessionOf($second)['status']);
        self::assertSame('pending', $second->payment->status);
    }

    public function testASessionPaidAtTheSimulatorStopsANewStart(): void
    {
        [$orderId, $token] = $this->order();
        $first = $this->start($orderId, $token, 'demo-card', 'first');
        $this->connection->executeStatement("UPDATE payment_simulator_transaction SET status = 'paid', decided_at = now() WHERE id = ?", [$this->sessionOf($first)['id']]);

        try {
            $this->start($orderId, $token, 'demo-transfer', 'second');
            self::fail('A new payment was started while the first was paid.');
        } catch (PaymentInProgress) {
            $this->addToAssertionCount(1);
        }

        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM payment_payment WHERE id = ?', [$first->payment->paymentId]));
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM payment_payment WHERE order_id = ?', [$orderId]));
    }

    /**
     * @return array{string, string, string} the id, the access token and the number of a new guest order
     */
    private function order(): array
    {
        [$placement] = PaymentFixture::placement($this->connection);
        $order = PaymentFixture::placed($this->commandBus->dispatch($placement)->last(HandledStamp::class)?->getResult())->order;
        self::assertNotNull($order->accessToken);

        return [$order->orderId, $order->accessToken, $order->number];
    }

    private function start(string $orderId, string $token, string $provider, string $key): StartedPayment
    {
        $started = $this->commandBus->dispatch(new StartPayment($orderId, PaymentAccess::guest($token), $provider, $key))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StartedPayment::class, $started);

        return $started;
    }

    private static function pageUrl(string $provider, mixed $id): string
    {
        $publicUrl = $_SERVER['PAYMENT_SIMULATOR_PUBLIC_URL'] ?? null;
        self::assertIsString($publicUrl);
        self::assertIsString($id);

        return rtrim($publicUrl, '/').'/payment-simulator/'.$provider.'/pay/'.$id;
    }

    private static function returnUrl(): string
    {
        $storeUrl = $_SERVER['STORE_URL'] ?? null;
        self::assertIsString($storeUrl);

        return rtrim($storeUrl, '/').'/checkout/confirmation';
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionOf(StartedPayment $started): array
    {
        $row = $this->connection->fetchAssociative('SELECT t.* FROM payment_simulator_transaction t JOIN payment_payment p ON p.provider_payment_id = t.id::text WHERE p.id = ?', [$started->payment->paymentId]);
        self::assertIsArray($row);

        return $row;
    }
}
