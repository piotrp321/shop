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
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    private const string DESCRIPTION = 'Submits a request for pieces of a delivered order: a return (`withdrawal`) until 14 days after the delivery, a complaint until 24 months '
        .'after it, both until the end of that day in Europe/Warsaw (`returnRequestWindow` of the order). The pieces are those still free to request: '
        .'ordered, minus returned, minus those in the requests waiting for a decision (`requestableQuantity` of the line). Staff accepts it (a return of '
        .'the order with its refund) or rejects it with a reason; an email confirms the receipt. The `Idempotency-Key` identifies the request: sending it '
        .'again with the same content answers 200 with the same request and changes nothing; the same key with other content is a 409 that tells nothing '
        .'about the earlier request.';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/me/orders/{orderId}/return-requests', name: 'ordering_customer_return_request', methods: ['POST'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::RETURN_REQUEST, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    #[Security(name: 'shop')]
    #[OA\Post(
        operationId: 'submitCustomerReturnRequest',
        summary: 'Submit a return or complaint request of an order of the customer',
        description: self::DESCRIPTION,
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Id of the order.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key of the request, chosen by the client (e.g. a UUID made when the form opens) and sent again on a retry: 1 to 100 characters, letters, digits, ".", "_", ":" or "-".', schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: '^[A-Za-z0-9._:-]{1,100}$')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SubmitReturnRequestRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The request submitted.', content: new OA\JsonContent(ref: '#/components/schemas/ReturnRequest')),
            new OA\Response(response: 200, description: 'The request of an earlier submission with this key and the same content: nothing changed.', content: new OA\JsonContent(ref: '#/components/schemas/ReturnRequest')),
            new ProblemResponse(400, 'The `Idempotency-Key` header is missing or malformed (problem details with `violations`), or the body is not valid JSON (problem details).'),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(404, 'No such order of the customer: unknown, of another customer, a guest order, or an id that is no UUID (problem details, one text for all).'),
            new ProblemResponse(409, 'The order is not delivered or the time of the kind is over, or the key was used by another request (problem details with a stable `type`, see `ReturnRequestConflictProblem`). Nothing is stored.', 'ReturnRequestConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field breaks its rules, or a line names a variant not of the order, twice, or more pieces than are free (problem details with Polish `violations` at the field, e.g. `lines[0].quantity`).'),
            new OA\Response(response: 429, description: 'Too many requests (10 an hour of the account of a customer, of the address of a guest): the rate limit of the requests. Nothing is stored, so a retry with the same `Idempotency-Key` is safe. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[OA\Post(
        operationId: 'submitGuestReturnRequest',
        summary: 'Submit a return or complaint request of an order of a guest',
        description: self::DESCRIPTION.' The access token of the order is the only key, as for `getGuestOrder`.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Id of the order.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'Order-Access-Token', in: 'header', required: true, description: 'The `accessToken` of the placed order.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key of the request, chosen by the client (e.g. a UUID made when the form opens) and sent again on a retry: 1 to 100 characters, letters, digits, ".", "_", ":" or "-".', schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: '^[A-Za-z0-9._:-]{1,100}$')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SubmitReturnRequestRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The request submitted.', content: new OA\JsonContent(ref: '#/components/schemas/ReturnRequest')),
            new OA\Response(response: 200, description: 'The request of an earlier submission with this key and the same content: nothing changed.', content: new OA\JsonContent(ref: '#/components/schemas/ReturnRequest')),
            new ProblemResponse(400, 'The `Idempotency-Key` header is missing or malformed (problem details with `violations`), or the body is not valid JSON (problem details).'),
            new ProblemResponse(401, 'An access token of a session was sent and is invalid (problem details, `WWW-Authenticate: Bearer`). None is needed.'),
            new ProblemResponse(404, 'No such order for this token: unknown, an id that is no UUID, a missing or wrong `Order-Access-Token`, or an order of a customer (problem details, one text for all).'),
            new ProblemResponse(409, 'The order is not delivered or the time of the kind is over, or the key was used by another request (problem details with a stable `type`, see `ReturnRequestConflictProblem`). Nothing is stored.', 'ReturnRequestConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field breaks its rules, or a line names a variant not of the order, twice, or more pieces than are free (problem details with Polish `violations` at the field, e.g. `lines[0].quantity`).'),
            new OA\Response(response: 429, description: 'Too many requests (10 an hour of the account of a customer, of the address of a guest): the rate limit of the requests. Nothing is stored, so a retry with the same `Idempotency-Key` is safe. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
