<?php

declare(strict_types=1);

namespace App\Review\Application\Command;

use App\Review\Application\Port\Clock;
use App\Review\Application\Port\PurchasedProducts;
use App\Review\Application\Port\StaffAlerts;
use App\Review\Application\View\OwnReviewView;
use App\Review\Domain\InvalidReviewInput;
use App\Review\Domain\ProductRatings;
use App\Review\Domain\ProductReview;
use App\Review\Domain\ReviewModifiedConcurrently;
use App\Review\Domain\ReviewNotAllowed;
use App\Review\Domain\ReviewNotFound;
use App\Review\Domain\ReviewRepository;
use App\Review\Domain\ReviewStatus;
use App\Review\Domain\ReviewUuid;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Writes the review of a customer in the transaction of command.bus: the right to review (a delivered order with the
 * product, D3), the lock of the review of the customer, then a new review or the change of the existing one (waiting
 * for moderation again, D4; a published one leaves the ratings of the product, with ProductRatingChanged in the outbox).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class WriteReviewHandler
{
    public function __construct(
        private PurchasedProducts $purchases,
        private ReviewRepository $reviews,
        private ProductRatings $ratings,
        private DomainEventPublisher $events,
        private Clock $clock,
        private StaffAlerts $alerts,
    ) {
    }

    /**
     * @throws ReviewNotFound             the product id is no UUID
     * @throws ReviewNotAllowed           the customer has not received the product
     * @throws InvalidReviewInput
     * @throws ReviewModifiedConcurrently the first review was written twice at once
     */
    public function __invoke(WriteReview $command): WrittenReview
    {
        if (!ReviewUuid::isValid($command->productId)) {
            throw ReviewNotFound::product();
        }
        $productId = strtolower($command->productId);
        if (!$this->purchases->received($command->customerId, $productId)) {
            throw new ReviewNotAllowed();
        }
        $now = $this->clock->now();
        $review = $this->reviews->lockOf($productId, $command->customerId);
        if (null === $review) {
            $review = ProductReview::submit(Uuid::v7()->toRfc4122(), $productId, $command->customerId, $command->customerName, $command->rating, $command->body, $now);
            $this->reviews->add($review);
            $this->alerts->reviewPending($review->id(), $review->submittedAt());

            return new WrittenReview(OwnReviewView::of($review), true);
        }

        // A review already waiting stays one entry of the moderation queue: only one back from a moderation is news.
        $wasPending = ReviewStatus::Pending === $review->status();
        $delta = $review->edit($command->customerName, $command->rating, $command->body, $now);
        $this->reviews->save($review);
        if (!$wasPending) {
            $this->alerts->reviewPending($review->id(), $review->submittedAt());
        }
        if (null !== $delta) {
            $this->ratings->apply($productId, $delta);
        }
        $this->events->publish(...$review->pullEvents());

        return new WrittenReview(OwnReviewView::of($review), false);
    }
}
