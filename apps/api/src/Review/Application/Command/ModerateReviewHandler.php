<?php

declare(strict_types=1);

namespace App\Review\Application\Command;

use App\Review\Application\Port\Clock;
use App\Review\Domain\ProductRatings;
use App\Review\Domain\ReviewModifiedConcurrently;
use App\Review\Domain\ReviewNotFound;
use App\Review\Domain\ReviewRepository;
use App\Review\Domain\ReviewTransitionNotAllowed;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Approves or rejects a review in the transaction of command.bus: the lock of the review, its version against the one
 * the staff member saw, the decision, the ratings of the product when the publication changed (D6) and
 * ProductRatingChanged in the outbox.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ModerateReviewHandler
{
    public function __construct(
        private ReviewRepository $reviews,
        private ProductRatings $ratings,
        private DomainEventPublisher $events,
        private Clock $clock,
    ) {
    }

    /**
     * @throws ReviewNotFound             also for an id that is no UUID
     * @throws ReviewModifiedConcurrently the version is not the stored one
     * @throws ReviewTransitionNotAllowed
     */
    public function __invoke(ModerateReview $command): void
    {
        $review = $this->reviews->lock($command->reviewId);
        if ($review->version() !== $command->expectedVersion) {
            throw new ReviewModifiedConcurrently();
        }
        $now = $this->clock->now();
        $delta = $command->approve ? $review->approve($command->staffId, $now) : $review->reject($command->staffId, $now);
        $this->reviews->save($review);
        if (null !== $delta) {
            $this->ratings->apply($review->productId(), $delta);
        }
        $this->events->publish(...$review->pullEvents());
    }
}
