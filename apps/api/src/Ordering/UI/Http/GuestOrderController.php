<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\CartReference;
use App\Shared\Infrastructure\Http\RateLimit;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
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
    #[OA\Post(
        operationId: 'placeGuestOrder',
        summary: 'Place an order of a guest cart',
        description: 'Orders every line of the guest cart in one transaction: the quantities come from the cart, the prices from Pricing and '
            .'the names from Catalog at this moment, the units are reserved and the cart is emptied (it stays open). The order takes no lines, '
            .'quantities or prices from the body; unknown keys are ignored. `expectedLines` is only compared with the lines of the cart and `expectedTotalGross` '
            .'only with the computed gross total. '
            .'The optional `discountCode` (the code of the checkout) discounts the order: its gross total is after the discount and the usage of the code is recorded with the order (once, also on a replay). '
            .'The required `deliveryMethodId` is the delivery method chosen in the checkout: the order keeps a copy of it and its cost (Pricing quotes it with the basket: the free delivery threshold against the goods before the cart discount and the code, a free delivery promotion; it splits it over their VAT rates), and the gross total includes it. '
            .'The `Idempotency-Key` identifies the request: sending it again with the same cart and content answers 200 with the same order and '
            .'changes nothing, also once the cart expired or was merged; the same key with another cart or other content is a 409 that tells '
            .'nothing about the order. The order cannot be read later, so there is no `Location`.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key of the request, chosen by the client (e.g. a UUID made when the checkout opens) and sent again on a retry: 1 to 100 characters, letters, digits, ".", "_", ":" or "-".', schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: '^[A-Za-z0-9._:-]{1,100}$')),
        ],
        responses: [
            new OA\Response(response: 201, description: 'The order placed.', content: new OA\JsonContent(ref: '#/components/schemas/OrderView')),
            new OA\Response(response: 200, description: 'The order of an earlier request with this key, the same cart and the same content: nothing changed.', content: new OA\JsonContent(ref: '#/components/schemas/OrderView')),
            new ProblemResponse(400, 'The `Idempotency-Key` header is missing or malformed (problem details with `violations`), or the body is not valid JSON (problem details).'),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new ProblemResponse(404, 'No such guest cart: unknown, expired or merged, or the id of a customer cart (problem details).'),
            new ProblemResponse(409, 'The cart is empty, has other lines or quantities than `expectedLines` (checked right after an empty cart, also at the same total), has more than 10 lines or more than 10 units of a line (a guest order is limited so that it cannot reserve much stock), has a line that cannot be bought (no current price, unknown variant), more units than available (never told how many), a delivery method that is unknown or no longer active, a gross total other than `expectedTotalGross` (after the discount of the code, with the delivery), a discount code that gives no discount (invalid, used up, or the subtotal below its minimum), too many orders waiting for their payment from the address of the client or of the email (the same answer for both), or the key was used by another request. Problem details with a stable `type` for each cause (see `OrderConflictProblem`) and a Polish `detail`. Nothing is ordered or reserved.', 'OrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing, of a wrong type or invalid (problem details with Polish `violations`, one per field); a request without `deliveryMethodId` (a checkout from before the delivery) or without `expectedLines` (a checkout from before the list) asks to refresh the page.'),
            new OA\Response(response: 429, description: 'Too many orders from the address of the client (the rate limit of the order placement, spec: docs/features/hardening/spec.md), or, for an order with a `discountCode`, too many attempts of a discount code from the address (the limit shared with the preview of a code in the cart): that 429 has the `type` `tag:piotrp321.github.io,2026:shop/problems/discount-code-attempts`, and the order would pass without the code. Nothing is ordered or reserved, so a retry with the same `Idempotency-Key` is safe. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, ProblemResponse::OPTIONAL_ISSUER_UNAVAILABLE),
        ],
    )]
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
