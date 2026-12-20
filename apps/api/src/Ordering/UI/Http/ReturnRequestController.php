<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Ordering\Application\Command\SubmitReturnRequest;
use App\Ordering\Application\Command\SubmittedReturnRequest;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\OrderNotFound;
use App\Shared\Infrastructure\Http\RateLimit;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * A customer (the `sub` of the token) or a guest (the access token of the order, header `Order-Access-Token`) submits
 * a return or complaint request of a delivered order (docs/features/post-sale/spec.md). Both routes have the limit
 * `return_request` (D4) and answer 201 with the request, 200 with the request of an earlier submission with the same
 * Idempotency-Key and content. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ReturnRequestController
{
    use HandleTrait;

    private const string ACCESS_TOKEN = 'Order-Access-Token';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/me/orders/{orderId}/return-requests', name: 'ordering_customer_return_request', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::RETURN_REQUEST, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    public function customer(
        Request $request,
        string $orderId,
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        SubmitReturnRequestRequest $body,
    ): JsonResponse {
        return $this->submit($request, $orderId, OrderAccess::customer($customer->id()), $body);
    }

    #[Route('/api/v1/orders/{orderId}/return-requests', name: 'ordering_guest_return_request', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::RETURN_REQUEST, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_GUEST])]
    public function guest(
        Request $request,
        string $orderId,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        SubmitReturnRequestRequest $body,
    ): JsonResponse {
        $token = (string) $request->headers->get(self::ACCESS_TOKEN);
        if ('' === $token) {
            throw new OrderNotFound();
        }

        return $this->submit($request, $orderId, OrderAccess::guest($token), $body);
    }

    private function submit(Request $request, string $orderId, OrderAccess $access, SubmitReturnRequestRequest $body): JsonResponse
    {
        // Validated by the payload mapping: a string and strings or null.
        \assert(\is_string($body->kind) && (null === $body->reason || \is_string($body->reason)) && (null === $body->description || \is_string($body->description)));
        $key = IdempotencyKeyHeader::of($request);
        try {
            $submitted = $this->handle(new SubmitReturnRequest($orderId, $access, $key, $body->kind, $body->reason, $body->description, $body->lines()));
        } catch (InvalidReturnQuantities $refused) {
            throw ReturnLinesInput::unprocessable($body, $refused);
        }
        \assert($submitted instanceof SubmittedReturnRequest);

        return new JsonResponse(ReturnRequestJson::of($submitted->request), $submitted->replayed ? Response::HTTP_OK : Response::HTTP_CREATED);
    }
}
