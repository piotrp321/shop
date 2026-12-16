<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

use App\Review\Application\Port\ListedReview;
use App\Shared\Domain\CursorText;

/**
 * The position after a review in the list of the panel, (submitted_at, id) descending, handed out as opaque text
 * (CursorText) of `{"v": moment in seconds, "i": id}`.
 */
final readonly class BackofficeReviewCursor
{
    private function __construct(public \DateTimeImmutable $submittedAt, public string $id)
    {
    }

    public static function after(ListedReview $review): self
    {
        return new self($review->submittedAt, $review->id);
    }

    /**
     * @throws InvalidReviewCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['v', 'i']) ?? throw new InvalidReviewCursor();
        if (!CursorText::isUuid($data['i'])) {
            throw new InvalidReviewCursor();
        }

        return new self(CursorText::decodeMoment($data['v'], CursorText::SECONDS) ?? throw new InvalidReviewCursor(), $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['v' => CursorText::moment($this->submittedAt, CursorText::SECONDS), 'i' => $this->id]);
    }
}
