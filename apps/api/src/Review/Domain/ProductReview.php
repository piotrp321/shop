<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Text;

/**
 * The review of a product by a customer (docs/features/reviews/spec.md): one per product and customer, a rating 1–5
 * and an optional text. Every write of the customer waits for moderation; staff approves (published, counted in the
 * ratings of the product) or rejects it, never changing what the customer wrote. A change of what is published
 * returns its RatingDelta and records ProductRatingChanged.
 */
final class ProductReview
{
    public const int BODY_MAX_LENGTH = 2000;
    /** The characters of the forbidden ones of Text that a text of several lines allows. */
    public const string BODY_ALLOWED = "\n";
    /** The signature of an account without a name. */
    public const string ANONYMOUS = 'Klient';

    /** @var list<DomainEvent> */
    private array $events = [];

    private function __construct(
        private readonly string $id,
        private readonly string $productId,
        private readonly string $customerId,
        private string $authorName,
        private int $rating,
        private ?string $body,
        private ReviewStatus $status,
        private \DateTimeImmutable $submittedAt,
        private ?\DateTimeImmutable $moderatedAt,
        private ?string $moderatedBy,
        private readonly int $version,
    ) {
    }

    /**
     * The first review of the customer for the product, waiting for moderation. The caller has checked that the
     * customer received the product (D3).
     *
     * @param string $customerName the full name of the account; the review keeps "First L."
     *
     * @throws InvalidReviewInput
     * @throws \InvalidArgumentException an id that is no UUID
     */
    public static function submit(string $id, string $productId, string $customerId, string $customerName, int $rating, ?string $body, \DateTimeImmutable $now): self
    {
        return new self(
            ReviewUuid::normalise($id, 'ReviewId'),
            ReviewUuid::normalise($productId, 'ProductId'),
            $customerId,
            self::authorNameOf($customerName),
            self::ratingOf($rating),
            self::bodyOf($body),
            ReviewStatus::Pending,
            $now,
            null,
            null,
            1,
        );
    }

    public static function reconstitute(string $id, string $productId, string $customerId, string $authorName, int $rating, ?string $body, ReviewStatus $status, \DateTimeImmutable $submittedAt, ?\DateTimeImmutable $moderatedAt, ?string $moderatedBy, int $version): self
    {
        return new self($id, $productId, $customerId, $authorName, $rating, $body, $status, $submittedAt, $moderatedAt, $moderatedBy, $version);
    }

    /**
     * The customer changes the review: it waits for moderation again (D4), and a published one leaves the ratings of
     * the product until it is approved again.
     *
     * @throws InvalidReviewInput
     */
    public function edit(string $customerName, int $rating, ?string $body, \DateTimeImmutable $now): ?RatingDelta
    {
        $newRating = self::ratingOf($rating);
        $newBody = self::bodyOf($body);
        $delta = ReviewStatus::Approved === $this->status ? $this->changed(RatingDelta::removed($this->rating), $now) : null;
        $this->authorName = self::authorNameOf($customerName);
        $this->rating = $newRating;
        $this->body = $newBody;
        $this->status = ReviewStatus::Pending;
        $this->submittedAt = $now;
        $this->moderatedAt = null;
        $this->moderatedBy = null;

        return $delta;
    }

    /**
     * Staff publishes a waiting or rejected review.
     *
     * @param string $staffId the `sub` of the staff member
     *
     * @throws ReviewTransitionNotAllowed the review is published already
     */
    public function approve(string $staffId, \DateTimeImmutable $now): RatingDelta
    {
        if (ReviewStatus::Approved === $this->status) {
            throw new ReviewTransitionNotAllowed($this->status);
        }
        $this->moderated(ReviewStatus::Approved, $staffId, $now);

        return $this->changed(RatingDelta::added($this->rating), $now);
    }

    /**
     * Staff hides a waiting or published review; a published one leaves the ratings of the product.
     *
     * @throws ReviewTransitionNotAllowed the review is rejected already
     */
    public function reject(string $staffId, \DateTimeImmutable $now): ?RatingDelta
    {
        if (ReviewStatus::Rejected === $this->status) {
            throw new ReviewTransitionNotAllowed($this->status);
        }
        $delta = ReviewStatus::Approved === $this->status ? $this->changed(RatingDelta::removed($this->rating), $now) : null;
        $this->moderated(ReviewStatus::Rejected, $staffId, $now);

        return $delta;
    }

    /**
     * "Jan K." of "Jan Kowalski": the first word and the initial of the last one; one word as it is; an empty name is
     * ANONYMOUS. Words are separated by Unicode white space.
     */
    public static function authorNameOf(string $fullName): string
    {
        $words = preg_split('/[\s\p{Z}]+/u', Text::normalize($fullName), -1, \PREG_SPLIT_NO_EMPTY);
        if (false === $words || [] === $words || Text::hasForbiddenCharacters($fullName)) {
            return self::ANONYMOUS;
        }
        $first = mb_substr($words[0], 0, 50, 'UTF-8');
        if (1 === \count($words)) {
            return $first;
        }

        return $first.' '.mb_strtoupper(mb_substr($words[\count($words) - 1], 0, 1, 'UTF-8'), 'UTF-8').'.';
    }

    /**
     * @return list<DomainEvent>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function productId(): string
    {
        return $this->productId;
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    public function authorName(): string
    {
        return $this->authorName;
    }

    public function rating(): int
    {
        return $this->rating;
    }

    public function body(): ?string
    {
        return $this->body;
    }

    public function status(): ReviewStatus
    {
        return $this->status;
    }

    public function submittedAt(): \DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function moderatedAt(): ?\DateTimeImmutable
    {
        return $this->moderatedAt;
    }

    public function moderatedBy(): ?string
    {
        return $this->moderatedBy;
    }

    public function version(): int
    {
        return $this->version;
    }

    private function moderated(ReviewStatus $status, string $staffId, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->moderatedAt = $now;
        $this->moderatedBy = $staffId;
    }

    private function changed(RatingDelta $delta, \DateTimeImmutable $now): RatingDelta
    {
        $this->events[] = new ProductRatingChanged($this->productId, $now);

        return $delta;
    }

    /**
     * @throws InvalidReviewInput
     */
    private static function ratingOf(int $rating): int
    {
        return $rating >= 1 && $rating <= 5 ? $rating : throw InvalidReviewInput::rating();
    }

    /**
     * The text trimmed by the rule of Text with its line breaks; an empty one is no text.
     *
     * @throws InvalidReviewInput
     */
    private static function bodyOf(?string $body): ?string
    {
        if (null === $body) {
            return null;
        }
        if (Text::hasForbiddenCharacters($body, self::BODY_ALLOWED)) {
            throw InvalidReviewInput::bodyCharacters();
        }
        $trimmed = Text::normalize($body);
        if (Text::length($trimmed) > self::BODY_MAX_LENGTH) {
            throw InvalidReviewInput::bodyTooLong();
        }

        return '' === $trimmed ? null : $trimmed;
    }
}
