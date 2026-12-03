<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\ListedPromotion;
use App\Shared\Domain\CursorText;

/**
 * The position after a promotion in the order of the list (starts_at descending, then id). Handed out as opaque text
 * (CursorText) of a JSON object `{"t": start, "i": id}`. The start is stored in whole seconds.
 */
final readonly class PromotionCursor
{
    private function __construct(
        public \DateTimeImmutable $startsAt,
        public string $id,
    ) {
    }

    public static function after(ListedPromotion $promotion): self
    {
        return new self($promotion->startsAt, $promotion->id);
    }

    /**
     * @throws InvalidPromotionCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['t', 'i']) ?? throw new InvalidPromotionCursor();
        $startsAt = CursorText::decodeMoment($data['t'], CursorText::SECONDS);
        if (null === $startsAt || !CursorText::isUuid($data['i'])) {
            throw new InvalidPromotionCursor();
        }

        return new self($startsAt, $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['t' => CursorText::moment($this->startsAt, CursorText::SECONDS), 'i' => $this->id]);
    }
}
