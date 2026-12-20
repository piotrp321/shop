<?php

declare(strict_types=1);

namespace App\Payment\UI\Http;

use App\Payment\Application\OrderNotFound;
use App\Payment\Application\PaymentAccess;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A guest reaches the payment of an order by the access token given when the order was placed (header
 * `Order-Access-Token`), without a token of a session. Without the header, with another token or for an order of a
 * customer the order is not found. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class GuestPaymentController
{
    private const string ACCESS_TOKEN = 'Order-Access-Token';

    public function __construct(private PaymentEndpoints $endpoints)
    {
    }

    #[Route('/api/v1/orders/{orderId}/payments', name: 'payment_guest_start', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::PAYMENT_START, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_GUEST])]
    public function start(
        Request $request,
        string $orderId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        StartPaymentRequest $payment,
    ): JsonResponse {
        return $this->endpoints->start($request, $orderId, self::access($request), $payment);
    }

    #[Route('/api/v1/orders/{orderId}/payment', name: 'payment_guest_status', methods: ['GET'])]
    public function status(Request $request, string $orderId): JsonResponse
    {
        return $this->endpoints->status($orderId, self::access($request));
    }

    /**
     * Without the header (or with an empty one) there is no access, which is the 404 of every other case.
     */
    private static function access(Request $request): PaymentAccess
    {
        $token = (string) $request->headers->get(self::ACCESS_TOKEN);

        return '' === $token ? throw new OrderNotFound() : PaymentAccess::guest($token);
    }
}
