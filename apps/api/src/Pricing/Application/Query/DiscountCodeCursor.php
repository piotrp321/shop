<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\ListedDiscountCode;
use App\Shared\Domain\CursorText;

/**
 * The position after a code in the order of the list (created_at descending, then id). Handed out as opaque text
 * (CursorText) of a JSON object `{"t": creation, "i": id}`. The creation is stored in whole seconds.
 */
final readonly class DiscountCodeCursor
{
    private function __construct(
        public \DateTimeImmutable $createdAt,
        public string $id,
    ) {
    }

    public static function after(ListedDiscountCode $code): self
    {
        return new self($code->createdAt, $code->id);
    }

    /**
     * @throws InvalidDiscountCodeCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['t', 'i']) ?? throw new InvalidDiscountCodeCursor();
        $createdAt = CursorText::decodeMoment($data['t'], CursorText::SECONDS);
        if (null === $createdAt || !CursorText::isUuid($data['i'])) {
            throw new InvalidDiscountCodeCursor();
        }

        return new self($createdAt, $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['t' => CursorText::moment($this->createdAt, CursorText::SECONDS), 'i' => $this->id]);
    }
}
