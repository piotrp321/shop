<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Provider;

use App\Payment\Application\InvalidWebhook;
use App\Payment\Application\Port\PaymentProvider;
use App\Payment\Application\ProviderEvent;
use App\Payment\Application\ProviderSession;
use App\Payment\Application\SessionCancellation;
use App\Payment\Domain\Amount;
use App\Payment\Domain\PaymentId;
use App\Payment\Domain\ProviderCode;
use App\Payment\Domain\ProviderPaymentId;
use App\PaymentSimulator\Provider;
use App\PaymentSimulator\Sessions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Szybki przelew (demo)": demo-transfer of the simulator, called in the process (spec: "Port PaymentProvider
 * i adaptery"). A transaction is opened by PaymentSimulator\Sessions and cancelled by its CancelTransaction
 * (SimulatorSessions).
 * Its webhooks carry `X-Signature`, the hex HMAC-SHA256 of the raw body with the webhook secret, and `{eventId,
 * transactionId, merchantRef, status: PAID | REJECTED, amount, currency, paidAt (RFC 3339, with PAID)}`. An empty webhook
 * secret refuses every webhook before the signature is read.
 */
final readonly class DemoTransferProvider implements PaymentProvider
{
    private const string SIGNATURE_HEADER = 'x-signature';

    public function __construct(
        private Sessions $simulator,
        #[Autowire(service: 'command.bus')]
        private MessageBusInterface $commandBus,
        #[\SensitiveParameter, Autowire(env: 'PAYMENT_DEMO_TRANSFER_WEBHOOK_SECRET')]
        private string $webhookSecret,
    ) {
    }

    public function code(): ProviderCode
    {
        return ProviderCode::DemoTransfer;
    }

    public function createSession(PaymentId $paymentId, Amount $amount, string $orderNumber, string $returnUrl, \DateTimeImmutable $expiresAt): ProviderSession
    {
        [$id, $url] = $this->simulator->openTransfer($orderNumber, $amount->minorUnits(), $amount->currency()->value, $returnUrl, $expiresAt);

        return new ProviderSession(ProviderPaymentId::fromString($id), $url);
    }

    public function cancelSession(ProviderPaymentId $providerPaymentId): SessionCancellation
    {
        return SimulatorSessions::cancel($this->commandBus, $providerPaymentId, Provider::DemoTransfer);
    }

    public function parseWebhook(array $headers, string $rawBody, \DateTimeImmutable $now): ProviderEvent
    {
        if ('' === $this->webhookSecret) {
            throw InvalidWebhook::emptySecret();
        }
        $signature = $headers[self::SIGNATURE_HEADER] ?? '';
        if ('' === $signature) {
            throw InvalidWebhook::signature('no X-Signature header');
        }
        if (!hash_equals(hash_hmac('sha256', $rawBody, $this->webhookSecret), $signature)) {
            throw InvalidWebhook::signature('X-Signature does not match the body');
        }

        $data = WebhookFields::object($rawBody);
        $eventId = WebhookFields::eventId($data, 'eventId');
        $transactionId = WebhookFields::providerPaymentId($data, 'transactionId');
        $minorUnits = $data['amount'] ?? null;
        $amount = WebhookFields::amount(\is_int($minorUnits) ? $minorUnits : null, $data, 'amount', 'currency');

        return match (WebhookFields::string($data, 'status')) {
            'PAID' => ProviderEvent::succeeded($eventId, $transactionId, $amount, WebhookFields::rfc3339($data, 'paidAt')),
            'REJECTED' => ProviderEvent::failed($eventId, $transactionId, $amount),
            default => throw InvalidWebhook::body('status'),
        };
    }
}
