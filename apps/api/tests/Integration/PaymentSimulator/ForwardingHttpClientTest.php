<?php

declare(strict_types=1);

namespace App\Tests\Integration\PaymentSimulator;

use App\PaymentSimulator\Provider;
use App\PaymentSimulator\Sessions;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use App\Tests\Support\KernelForwardingHttpClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The HTTP client of the webhooks of the simulator and of its payment page in the tests (KernelForwardingHttpClient),
 * on the `test_messaging` kernel: a request reaches another instance of the kernel, with its headers and body, and what
 * that instance stores is in the database of the caller. The delivery of the simulator reaches whatever answers at the
 * path of the webhook, and a 4xx ends it.
 */
final class ForwardingHttpClientTest extends MessagingKernelTestCase
{
    public function testThePaymentPageAndTheDecisionWorkThroughTheClient(): void
    {
        [$id] = $this->open(static fn (Sessions $sessions): array => $sessions->open(Provider::DemoCard, 'R-100078', 4_200, 'PLN', 'https://shop.test/ok', new \DateTimeImmutable('2030-01-01T00:00:00Z')));

        $page = $this->client()->request('GET', $this->base().'/payment-simulator/demo-card/pay/'.$id);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('R-100078', $page->getContent());

        $decision = $this->client()->request('POST', $this->base().'/payment-simulator/demo-card/pay/'.$id, [
            'body' => ['_token' => hash_hmac('sha256', $id, $this->env('PAYMENT_DEMO_CARD_WEBHOOK_SECRET')), 'decision' => 'pay'],
            'max_redirects' => 0,
        ]);
        self::assertSame(303, $decision->getStatusCode());
        self::assertSame('https://shop.test/ok', $decision->getHeaders(false)['location'][0]);
        self::assertSame('paid', $this->connection()->fetchOne('SELECT status FROM payment_simulator_transaction WHERE id = ?', [$id]));
        self::assertSame(1, $this->rows('payment_simulator'), 'the other kernel wrote the delivery to the Doctrine transport');
    }

    public function testTheDeliveryOfTheSimulatorGoesThroughTheClientAndAClientErrorEndsIt(): void
    {
        $forwarding = KernelForwardingHttpClient::create('test_messaging');
        $delivered = [];
        // The delivery handler uses a spy around the forwarding client (a worker resets the services after a message,
        // which would also reset the count of the client itself).
        self::getContainer()->set('app.payment_http_client', new MockHttpClient(static function (string $method, string $url, array $options) use ($forwarding, &$delivered) {
            $delivered[] = $method.' '.$url;

            return $forwarding->request($method, $url, $options);
        }));
        [$id] = $this->open(static fn (Sessions $sessions): array => $sessions->open(Provider::DemoTransfer, 'R-100079', 4_200, 'PLN', 'https://shop.test/back', new \DateTimeImmutable('2030-01-01T00:00:00Z')));
        $decision = $forwarding->request('POST', $this->base().'/payment-simulator/demo-transfer/pay/'.$id, [
            'body' => ['_token' => hash_hmac('sha256', $id, $this->env('PAYMENT_DEMO_TRANSFER_WEBHOOK_SECRET')), 'decision' => 'pay'],
            'max_redirects' => 0,
        ]);
        self::assertSame(303, $decision->getStatusCode());

        $this->consume('payment_simulator');

        // Whatever answers at /api/v1/payments/webhooks/demo-transfer in the other kernel (no webhook endpoint
        // exists yet: a 401 or 404; later the endpoint itself: a 2xx or 4xx) must end the delivery.
        self::assertSame(['POST '.rtrim($this->env('PAYMENT_WEBHOOK_BASE_URL'), '/').'/api/v1/payments/webhooks/demo-transfer'], $delivered, 'the handler delivered through the client');
        self::assertSame(0, $this->rows('payment_simulator'));
        self::assertSame(0, $this->rows('failed'));
    }

    private function client(): MockHttpClient
    {
        $client = self::getContainer()->get('app.payment_http_client');
        self::assertInstanceOf(HttpClientInterface::class, $client);
        self::assertInstanceOf(MockHttpClient::class, $client);

        return $client;
    }

    private function base(): string
    {
        return rtrim($this->env('PAYMENT_WEBHOOK_BASE_URL'), '/');
    }

    /**
     * Opens a transaction in this kernel and forgets it, so what the other kernel decides is read from the database.
     *
     * @param \Closure(Sessions): array{string, string} $open
     *
     * @return array{string, string}
     */
    private function open(\Closure $open): array
    {
        $sessions = self::getContainer()->get(Sessions::class);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(Sessions::class, $sessions);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $opened = $open($sessions);
        $entityManager->clear();

        return $opened;
    }

    private function env(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, $name.' is not set: is the stack up (make up)?');

        return $value;
    }
}
