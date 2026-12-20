<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\CartReference;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A guest places an order of the guest cart named in the body, without a token: the random cart id (from the signed
 * cookie of the store) is the key to the cart. A valid token changes nothing here; a customer uses /api/v1/me/orders.
 * Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class GuestOrderController
{
    public function __construct(private OrderPlacement $placement)
    {
    }

    #[Route('/api/v1/orders', name: 'ordering_guest_place', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::ORDER_PLACEMENT, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_GUEST])]
    public function __invoke(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        PlaceGuestOrderRequest $order,
    ): JsonResponse {
        // Validated by the payload mapping: a UUID string and a string.
        \assert(\is_string($order->cartId) && \is_string($order->email));

        return $this->placement->place($request, CartReference::guest($order->cartId), $order->email, $order);
    }
}
