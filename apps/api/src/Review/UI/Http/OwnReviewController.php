<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Review\Application\Command\WriteReview;
use App\Review\Application\Command\WrittenReview;
use App\Review\Application\Query\GetOwnReview;
use App\Review\Application\View\OwnReviewStateView;
use App\Shared\Infrastructure\Http\RateLimit;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The review of a product by the customer (the `sub` of the token): whether they may write it and its status, and the
 * write itself, which waits for moderation every time (docs/features/reviews/spec.md, D3, D4). Every response is
 * `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class OwnReviewController
{
    public function __construct(
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[Route('/api/v1/me/reviews/{productId}', name: 'review_own_review', methods: ['GET'])]
    #[Security(name: 'shop')]
    #[OA\Get(
        operationId: 'getOwnReview',
        summary: 'The review of a product by the customer',
        description: 'Whether the customer may review the product (an order with it delivered, also returned later, or a review already) and their review with its status.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'productId', in: 'path', required: true, description: 'Id of the product (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The state of the review.', content: new OA\JsonContent(ref: '#/components/schemas/OwnReviewState')),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(404, 'The id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function get(string $productId, #[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $state = $this->queryBus->dispatch(new GetOwnReview($productId, $customer->id()))->last(HandledStamp::class)?->getResult();
        \assert($state instanceof OwnReviewStateView);

        return new JsonResponse(ReviewJson::ownState($state));
    }

    #[Route('/api/v1/me/reviews/{productId}', name: 'review_write_own_review', methods: ['PUT'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::REVIEW_WRITE, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
    #[Security(name: 'shop')]
    #[OA\Put(
        operationId: 'writeOwnReview',
        summary: 'Write the review of a product',
        description: 'Writes the first review of the product by the customer or changes it. Every write waits for moderation (`pending`); a published '
            .'review leaves the store until it is approved again. The signature is the first name and the initial of the last name of the account '
            .'at the moment of the write. Only a customer with an order in which the product was delivered may review it.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'productId', in: 'path', required: true, description: 'Id of the product (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: WriteReviewRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The first review of the product, waiting for moderation.', content: new OA\JsonContent(ref: '#/components/schemas/OwnReview')),
            new OA\Response(response: 200, description: 'The review changed, waiting for moderation.', content: new OA\JsonContent(ref: '#/components/schemas/OwnReview')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(404, 'The id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The customer has no delivered order with the product, or the first review was written twice at once (problem details with a stable `type`, see `ReviewConflictProblem`). Nothing is stored.', 'ReviewConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field breaks its rules (problem details with Polish `violations` at the field).'),
            new OA\Response(response: 429, description: 'Too many writes (10 an hour of the account): the rate limit of the reviews. Nothing is stored. Problem details with a Polish `detail`; `Retry-After` tells the seconds to wait.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt.', schema: new OA\Schema(type: 'integer', minimum: 1))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem'))),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function write(
        string $productId,
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapRequestPayload(acceptFormat: 'json', validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)]
        WriteReviewRequest $body,
    ): JsonResponse {
        // Validated by the payload mapping: an integer and a string or null.
        \assert(\is_int($body->rating) && (null === $body->body || \is_string($body->body)));
        $written = $this->commandBus->dispatch(new WriteReview($productId, $customer->id(), $customer->name(), $body->rating, $body->body))->last(HandledStamp::class)?->getResult();
        \assert($written instanceof WrittenReview);

        return new JsonResponse(ReviewJson::own($written->review), $written->created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }
}
