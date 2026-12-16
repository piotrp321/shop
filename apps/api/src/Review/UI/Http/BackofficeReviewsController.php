<?php

declare(strict_types=1);

namespace App\Review\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Review\Application\Command\ModerateReview;
use App\Review\Application\Query\GetReviewSummary;
use App\Review\Application\Query\InvalidReviewCursor;
use App\Review\Application\Query\ListBackofficeReviews;
use App\Review\Application\View\BackofficeReviewListView;
use App\Review\Application\View\RatingSummaryView;
use App\Review\Domain\ReviewStatus;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The moderation of the reviews in the panel, right on the list (docs/features/reviews/spec.md, D5), under
 * `catalog.reviews.moderate`. The checks of a decision run in the order of the other commands of the panel: the token (401), the
 * permission (403, before the body), the body (400, 415, 422), the review (404), its version and status (409). Every response
 * is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeReviewsController
{
    private const string CONFLICT = 'The review changed since the given version (also when a decision that succeeded is sent again), or the decision does not change it (problem details with a stable `type`, see `ReviewModerationConflictProblem`). Nothing is changed.';

    public function __construct(
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[Route('/api/v1/admin/reviews', name: 'review_backoffice_reviews', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listReviews',
        summary: 'Reviews of products',
        description: 'A page of reviews (`perPage`, 25 by default), of one status or of all, the latest written by the customer first, then by id. The total is only on a first page '
            .'with a next one. Requires the `catalog.reviews.moderate` permission.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the reviews in this status; all without it.', schema: new OA\Schema(type: 'string', enum: BackofficeReviewListQuery::STATUSES)),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `nextCursor` of the previous page of the same status.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: BackofficeReviewListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ListBackofficeReviews::MAX_PER_PAGE, default: ListBackofficeReviews::DEFAULT_PER_PAGE)),
            new OA\Parameter(name: 'productId', in: 'query', required: false, description: 'Only the reviews of this product (UUID); combines with `status`, the cursor stays of the same filters.', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: '#/components/schemas/BackofficeReviewList')),
            new ProblemResponse(400, 'A parameter is invalid, or the cursor was not issued (problem details with Polish `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.reviews.moderate` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeReviewListQuery $query = new BackofficeReviewListQuery()): JsonResponse
    {
        $status = null === $query->status ? null : ReviewStatus::from($query->status);
        try {
            $list = $this->queryBus->dispatch(new ListBackofficeReviews($status, $query->after, $query->perPage, null === $query->productId ? null : strtolower($query->productId)))->last(HandledStamp::class)?->getResult();
        } catch (InvalidReviewCursor) {
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeReviewListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }
        \assert($list instanceof BackofficeReviewListView);

        return new JsonResponse(ReviewJson::backofficeList($list));
    }

    #[Route('/api/v1/admin/reviews/summary', name: 'review_backoffice_summary', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getReviewSummary',
        summary: 'Ratings of the shop',
        description: 'The published ratings of all products together: the average with one decimal (null without ratings), the count and the number and share '
            .'of each rating, 5 to 1. Requires the `catalog.reviews.moderate` permission.',
        tags: ['Reviews'],
        responses: [
            new OA\Response(response: 200, description: 'The summary, also an empty one.', content: new OA\JsonContent(ref: '#/components/schemas/RatingSummary')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.reviews.moderate` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function summary(): JsonResponse
    {
        $summary = $this->queryBus->dispatch(new GetReviewSummary())->last(HandledStamp::class)?->getResult();
        \assert($summary instanceof RatingSummaryView);

        return new JsonResponse(ReviewJson::summary($summary));
    }

    #[Route('/api/v1/admin/reviews/{reviewId}/approval', name: 'review_backoffice_approve', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'approveReview',
        summary: 'Publish a review',
        description: 'Publishes a waiting or rejected review: it is shown in the store and counts in the ratings of its product. Requires the `catalog.reviews.moderate` permission. '
            .'Send the `version` of the review you saw.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'reviewId', in: 'path', required: true, description: 'Review id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ModerateReviewRequest::class))),
        responses: [
            new OA\Response(response: 204, description: 'The review is published.'),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.reviews.moderate` permission (problem details).'),
            new ProblemResponse(404, 'No such review, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, self::CONFLICT, 'ReviewModerationConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type (problem details with Polish `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function approve(string $reviewId, #[CurrentUser] AuthenticatedStaffMember $staffMember, #[RequiredKeysBody] ModerateReviewRequest $decision): Response
    {
        return $this->decide($reviewId, $staffMember, $decision, true);
    }

    #[Route('/api/v1/admin/reviews/{reviewId}/rejection', name: 'review_backoffice_reject', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'rejectReview',
        summary: 'Reject a review',
        description: 'Hides a waiting or published review: a published one leaves the store and the ratings of its product. No reason; the text and the rating '
            .'of the customer are never changed. Requires the `catalog.reviews.moderate` permission. Send the `version` of the review you saw.',
        tags: ['Reviews'],
        parameters: [
            new OA\Parameter(name: 'reviewId', in: 'path', required: true, description: 'Review id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ModerateReviewRequest::class))),
        responses: [
            new OA\Response(response: 204, description: 'The review is rejected.'),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.reviews.moderate` permission (problem details).'),
            new ProblemResponse(404, 'No such review, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, self::CONFLICT, 'ReviewModerationConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type (problem details with Polish `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function reject(string $reviewId, #[CurrentUser] AuthenticatedStaffMember $staffMember, #[RequiredKeysBody] ModerateReviewRequest $decision): Response
    {
        return $this->decide($reviewId, $staffMember, $decision, false);
    }

    private function decide(string $reviewId, AuthenticatedStaffMember $staffMember, ModerateReviewRequest $decision, bool $approve): Response
    {
        // Validated by the payload mapping: an integer.
        \assert(\is_int($decision->expectedVersion));
        $this->commandBus->dispatch(new ModerateReview($reviewId, $decision->expectedVersion, $approve, $staffMember->id()));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
