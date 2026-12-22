<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Ordering\Application\CartReference;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The customer of the token (`sub` of the `shop` realm) places an order of the cart of the customer; the email is the
 * one of the token, never of the body. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final readonly class CustomerOrderController
{
    public function __construct(private OrderPlacement $placement)
    {
    }

    #[Route('/api/v1/me/orders', name: 'ordering_customer_place', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::ORDER_PLACEMENT, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    public function __invoke(
        Request $request,
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        PlaceCustomerOrderRequest $order,
    ): JsonResponse {
        return $this->placement->place($request, CartReference::customer($customer->id()), $customer->email(), $order);
    }
}
