<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Review\Application\Command\WriteReview;
use App\Review\Application\Command\WrittenReview;
use App\Review\Application\Query\GetOwnReview;
use App\Review\Application\View\OwnReviewStateView;
use App\Shared\Infrastructure\Http\RateLimit;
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
    public function get(string $productId, #[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        $state = $this->queryBus->dispatch(new GetOwnReview($productId, $customer->id()))->last(HandledStamp::class)?->getResult();
        \assert($state instanceof OwnReviewStateView);

        return new JsonResponse(ReviewJson::ownState($state));
    }

    #[Route('/api/v1/me/reviews/{productId}', name: 'review_write_own_review', methods: ['PUT'], defaults: [RateLimit::ROUTE_DEFAULT => RateLimit::REVIEW_WRITE, RateLimit::KEY_ROUTE_DEFAULT => RateLimit::BY_CUSTOMER])]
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
