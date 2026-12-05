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
 * "Karta płatnicza (demo)": demo-card of the simulator, called in the process (spec: "Port PaymentProvider
 * i adaptery"). A session is opened by PaymentSimulator\Sessions (the customer comes back to the same address after
 * paying or not) and expired by its CancelTransaction (SimulatorSessions).
 * Its webhooks carry `Card-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">` (one or more `v1`), valid
 * within 300 s of now either way, and `{id, type, data: {sessionId, reference, amount, currency, completedAt (Unix,
 * with checkout.completed)}}`; a type other than checkout.completed and checkout.failed is ignored. An empty webhook
 * secret refuses every webhook before the signature is read.
 */
final readonly class DemoCardProvider implements PaymentProvider
{
    private const string SIGNATURE_HEADER = 'card-signature';
    private const int TOLERANCE_SECONDS = 300;

    public function __construct(
        private Sessions $simulator,
        #[Autowire(service: 'command.bus')]
        private MessageBusInterface $commandBus,
        #[\SensitiveParameter, Autowire(env: 'PAYMENT_DEMO_CARD_WEBHOOK_SECRET')]
        private string $webhookSecret,
    ) {
    }

    public function code(): ProviderCode
    {
        return ProviderCode::DemoCard;
    }

    public function createSession(PaymentId $paymentId, Amount $amount, string $orderNumber, string $returnUrl, \DateTimeImmutable $expiresAt): ProviderSession
    {
        [$id, $url] = $this->simulator->openCard($orderNumber, $amount->minorUnits(), $amount->currency()->value, $returnUrl, $returnUrl, $expiresAt);

        return new ProviderSession(ProviderPaymentId::fromString($id), $url);
    }

    public function cancelSession(ProviderPaymentId $providerPaymentId): SessionCancellation
    {
        return SimulatorSessions::cancel($this->commandBus, $providerPaymentId, Provider::DemoCard);
    }

    public function parseWebhook(array $headers, string $rawBody, \DateTimeImmutable $now): ?ProviderEvent
    {
        $this->verify($headers[self::SIGNATURE_HEADER] ?? '', $rawBody, $now);

        $event = WebhookFields::object($rawBody);
        $type = WebhookFields::string($event, 'type');
        if (!\in_array($type, ['checkout.completed', 'checkout.failed'], true)) {
            return null;
        }
        $eventId = WebhookFields::eventId($event, 'id');
        $data = WebhookFields::nested($event, 'data');
        $sessionId = WebhookFields::providerPaymentId($data, 'sessionId');
        $amount = WebhookFields::amount(CardAmount::parse(WebhookFields::string($data, 'amount')), $data, 'amount', 'currency');

        return 'checkout.completed' === $type
            ? ProviderEvent::succeeded($eventId, $sessionId, $amount, WebhookFields::unixTime($data, 'completedAt'))
            : ProviderEvent::failed($eventId, $sessionId, $amount);
    }

    /**
     * `t=<unix>,v1=<hex>[,v1=<hex>…]`: a timestamp within the tolerance and one `v1` that matches.
     *
     * @throws InvalidWebhook
     */
    private function verify(string $header, string $rawBody, \DateTimeImmutable $now): void
    {
        if ('' === $this->webhookSecret) {
            throw InvalidWebhook::emptySecret();
        }
        if ('' === $header) {
            throw InvalidWebhook::signature('no Card-Signature header');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            if ('t' === $name && null === $timestamp && 1 === preg_match('/\A[1-9][0-9]{0,11}\z/', $value)) {
                $timestamp = (int) $value;
            } elseif ('v1' === $name) {
                $signatures[] = $value;
            }
        }
        if (null === $timestamp || [] === $signatures) {
            throw InvalidWebhook::signature('Card-Signature has no timestamp or no v1');
        }
        if (abs($now->getTimestamp() - $timestamp) > self::TOLERANCE_SECONDS) {
            throw InvalidWebhook::signature('the timestamp of Card-Signature is outside the tolerance of 300 s');
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->webhookSecret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw InvalidWebhook::signature('no v1 of Card-Signature matches the body');
    }
}
