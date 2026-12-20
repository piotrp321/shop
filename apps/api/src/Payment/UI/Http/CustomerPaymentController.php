<?php

declare(strict_types=1);

namespace App\Payment\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Payment\Application\PaymentAccess;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The customer of the token (`sub` of the `shop` realm) reaches the payment of own orders only; an order of somebody
 * else or of a guest is not found. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class CustomerPaymentController
{
    public function __construct(private PaymentEndpoints $endpoints)
    {
    }

    #[Route('/api/v1/me/orders/{orderId}/payments', name: 'payment_customer_start', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::PAYMENT_START, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    public function start(
        Request $request,
        string $orderId,
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        StartPaymentRequest $payment,
    ): JsonResponse {
        return $this->endpoints->start($request, $orderId, PaymentAccess::customer($customer->id()), $payment);
    }

    #[Route('/api/v1/me/orders/{orderId}/payment', name: 'payment_customer_status', methods: ['GET'])]
    public function status(string $orderId, #[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        return $this->endpoints->status($orderId, PaymentAccess::customer($customer->id()));
    }
}
