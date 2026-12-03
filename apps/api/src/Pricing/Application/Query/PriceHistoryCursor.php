<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Shared\Domain\CursorText;

/**
 * The position after a history entry in the order (changed_at descending, id descending): the keyset of the price
 * history. Handed out as opaque text (CursorText) of a JSON object `{"t": time, "i": id}`, with the time in
 * microseconds.
 */
final readonly class PriceHistoryCursor
{
    private function __construct(
        public \DateTimeImmutable $changedAt,
        public string $id,
    ) {
    }

    public static function after(PriceHistoryItem $item): self
    {
        return new self($item->changedAt, $item->id);
    }

    /**
     * @throws InvalidPriceHistoryCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['t', 'i']) ?? throw new InvalidPriceHistoryCursor();
        $changedAt = CursorText::decodeMoment($data['t'], CursorText::MICROSECONDS);
        if (null === $changedAt || !CursorText::isUuid($data['i'])) {
            throw new InvalidPriceHistoryCursor();
        }

        return new self($changedAt, $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['t' => CursorText::moment($this->changedAt, CursorText::MICROSECONDS), 'i' => $this->id]);
    }
}
