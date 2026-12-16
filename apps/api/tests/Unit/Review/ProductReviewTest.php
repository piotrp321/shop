<?php

declare(strict_types=1);

namespace App\Tests\Unit\Review;

use App\Review\Domain\InvalidReviewInput;
use App\Review\Domain\ProductRatingChanged;
use App\Review\Domain\ProductReview;
use App\Review\Domain\RatingDelta;
use App\Review\Domain\ReviewStatus;
use App\Review\Domain\ReviewTransitionNotAllowed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules of a review (docs/features/reviews/spec.md): its signature, text and rating, the moderation and the change
 * of the published ratings of its product each step makes.
 */
final class ProductReviewTest extends TestCase
{
    private const string PRODUCT = '0198a1f0-0000-7000-8000-000000000001';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function signatures(): iterable
    {
        yield 'first name and the initial of the last' => ['Jan Kowalski', 'Jan K.'];
        yield 'the last of several words' => ['Anna Maria Nowak-Wiśniewska', 'Anna N.'];
        yield 'a Polish initial in upper case' => ['zofia łęcka', 'zofia Ł.'];
        yield 'Unicode white space' => ["\u{00A0}Ewa\u{3000}Zając ", 'Ewa Z.'];
        yield 'one word' => ['Jan', 'Jan'];
        yield 'a long first word' => [str_repeat('a', 60).' B', str_repeat('a', 50).' B.'];
        yield 'empty' => ['', ProductReview::ANONYMOUS];
        yield 'white space only' => ["\u{00A0} ", ProductReview::ANONYMOUS];
        yield 'a control character' => ["Jan\u{0000} Kowalski", ProductReview::ANONYMOUS];
    }

    #[DataProvider('signatures')]
    public function testTheSignatureIsTheFirstNameAndTheInitialOfTheLastName(string $fullName, string $signature): void
    {
        self::assertSame($signature, ProductReview::authorNameOf($fullName));
    }

    public function testASubmittedReviewWaitsWithItsTrimmedTextAndNoChangeOfTheRatings(): void
    {
        $review = self::review(4, "  Dobre.\nPolecam.  ");

        self::assertSame([ReviewStatus::Pending, 4, "Dobre.\nPolecam.", 'Jan K.', 1], [$review->status(), $review->rating(), $review->body(), $review->authorName(), $review->version()]);
        self::assertSame([], $review->pullEvents());
        self::assertNull(self::review(5, " \u{200B}\u{00A0}")->body(), 'a text of white space only is no text');
        self::assertNull(self::review(5, null)->body());
    }

    /**
     * @return iterable<string, array{int, ?string, string}>
     */
    public static function invalidReviews(): iterable
    {
        yield 'rating 0' => [0, null, 'Ocena musi być liczbą od 1 do 5.'];
        yield 'rating 6' => [6, null, 'Ocena musi być liczbą od 1 do 5.'];
        yield 'a tab' => [5, "Dobre\tbuty", 'Treść opinii zawiera niedozwolone znaki.'];
        yield 'a line separator' => [5, "Dobre\u{2028}buty", 'Treść opinii zawiera niedozwolone znaki.'];
        yield '2001 characters' => [5, str_repeat('ż', 2001), 'Treść opinii może mieć najwyżej 2000 znaków.'];
    }

    #[DataProvider('invalidReviews')]
    public function testAnInvalidReviewIsRefused(int $rating, ?string $body, string $message): void
    {
        $this->expectException(InvalidReviewInput::class);
        $this->expectExceptionMessage($message);

        self::review($rating, $body);
    }

    public function testTwoThousandCharactersAreAllowed(): void
    {
        self::assertSame(2000, mb_strlen((string) self::review(5, str_repeat('ż', 2000))->body()));
    }

    public function testAnApprovalAddsTheRatingAndARejectionOfThePublishedReviewRemovesIt(): void
    {
        $review = self::review(4, null);

        self::assertEquals(RatingDelta::added(4), $review->approve('staff-1', new \DateTimeImmutable('2026-12-11 10:00:00')));
        self::assertSame([ReviewStatus::Approved, 'staff-1'], [$review->status(), $review->moderatedBy()]);
        self::assertEquals([new ProductRatingChanged(self::PRODUCT, new \DateTimeImmutable('2026-12-11 10:00:00'))], $review->pullEvents());

        self::assertEquals(RatingDelta::removed(4), $review->reject('staff-2', new \DateTimeImmutable('2026-12-11 11:00:00')));
        self::assertSame([ReviewStatus::Rejected, 'staff-2'], [$review->status(), $review->moderatedBy()]);
        self::assertCount(1, $review->pullEvents());

        self::assertEquals(RatingDelta::added(4), $review->approve('staff-1', new \DateTimeImmutable()), 'a rejected review may be published');
    }

    public function testARejectionOfAWaitingReviewChangesNoRating(): void
    {
        $review = self::review(2, null);

        self::assertNull($review->reject('staff-1', new \DateTimeImmutable()));
        self::assertSame([], $review->pullEvents());
    }

    public function testAReviewIsNeverApprovedOrRejectedTwice(): void
    {
        $approved = self::review(3, null);
        $approved->approve('staff-1', new \DateTimeImmutable());
        $rejected = self::review(3, null);
        $rejected->reject('staff-1', new \DateTimeImmutable());

        foreach ([[$approved->approve(...), 'Ta opinia jest już opublikowana.'], [$rejected->reject(...), 'Ta opinia jest już odrzucona.']] as [$decide, $message]) {
            try {
                $decide('staff-1', new \DateTimeImmutable());
                self::fail('A second decision.');
            } catch (ReviewTransitionNotAllowed $refused) {
                self::assertSame($message, $refused->getMessage());
            }
        }
    }

    public function testAChangeOfAPublishedReviewWaitsAgainAndTakesItsRatingOut(): void
    {
        $review = self::review(5, 'Super.');
        $review->approve('staff-1', new \DateTimeImmutable());
        $review->pullEvents();

        $delta = $review->edit('Jan Nowak', 2, null, new \DateTimeImmutable('2026-12-12 09:00:00'));

        self::assertEquals(RatingDelta::removed(5), $delta);
        self::assertSame([ReviewStatus::Pending, 2, null, 'Jan N.', null, null], [$review->status(), $review->rating(), $review->body(), $review->authorName(), $review->moderatedAt(), $review->moderatedBy()]);
        self::assertEquals(new \DateTimeImmutable('2026-12-12 09:00:00'), $review->submittedAt());
        self::assertCount(1, $review->pullEvents());
        self::assertNull(self::review(1, null)->edit('Jan Kowalski', 3, null, new \DateTimeImmutable()), 'a waiting review counts in no rating');
    }

    private static function review(int $rating, ?string $body): ProductReview
    {
        return ProductReview::submit('0198a1f0-0000-7000-8000-0000000000aa', self::PRODUCT, 'customer-1', 'Jan Kowalski', $rating, $body, new \DateTimeImmutable('2026-12-11 09:00:00'));
    }
}
