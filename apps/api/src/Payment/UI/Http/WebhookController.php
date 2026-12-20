<?php

declare(strict_types=1);

namespace App\Payment\UI\Http;

use App\Payment\Application\Command\HandleProviderWebhook;
use App\Payment\Application\InvalidWebhook;
use App\Payment\Application\PaymentProviders;
use App\Payment\Application\Port\Clock;
use App\Payment\Domain\ProviderCode;
use App\Shared\Infrastructure\Http\RateLimit;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\EnumRequirement;

/**
 * The webhooks of the payment providers, without a token (they are signed). The adapter of the provider verifies the
 * signature and reads the body, as the payload mapping of other endpoints does: an unknown provider is a 404 of the router, before the rate limit (identity-hardening D15), an
 * invalid webhook a 400 with one fixed text for every cause (the cause goes to the log), an event of a type the shop
 * does not handle a 204 without a command. HandleProviderWebhook does the rest. `private, no-store`
 * (PrivateResponseCacheSubscriber).
 */
final readonly class WebhookController
{
    public function __construct(
        private PaymentProviders $providers,
        private Clock $clock,
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/api/v1/payments/webhooks/{provider}', name: 'payment_webhook', methods: ['POST'], requirements: ['provider' => new EnumRequirement(ProviderCode::class)], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::PAYMENT_WEBHOOK, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_PROVIDER])]
    public function __invoke(Request $request, ProviderCode $provider): Response
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        try {
            $event = $this->providers->get($provider)->parseWebhook($headers, $request->getContent(), $this->clock->now());
        } catch (InvalidWebhook $invalid) {
            $this->logger->warning('Payment webhook refused.', ['provider' => $provider->value, 'cause' => $invalid->getMessage()]);

            throw new BadRequestHttpException('Invalid webhook.', $invalid);
        }

        if (null !== $event) {
            $this->commandBus->dispatch(new HandleProviderWebhook($provider, $event));
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
