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
use App\Shared\UI\Http\RequiredKeysBody;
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
    public function __construct(
        #[Autowire(service: 'query.bus')] private readonly MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[Route('/api/v1/admin/reviews', name: 'review_backoffice_reviews', methods: ['GET'])]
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
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function summary(): JsonResponse
    {
        $summary = $this->queryBus->dispatch(new GetReviewSummary())->last(HandledStamp::class)?->getResult();
        \assert($summary instanceof RatingSummaryView);

        return new JsonResponse(ReviewJson::summary($summary));
    }

    #[Route('/api/v1/admin/reviews/{reviewId}/approval', name: 'review_backoffice_approve', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::CATALOG_REVIEWS_MODERATE)]
    public function approve(string $reviewId, #[CurrentUser] AuthenticatedStaffMember $staffMember, #[RequiredKeysBody] ModerateReviewRequest $decision): Response
    {
        return $this->decide($reviewId, $staffMember, $decision, true);
    }

    #[Route('/api/v1/admin/reviews/{reviewId}/rejection', name: 'review_backoffice_reject', methods: ['POST'])]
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
