<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Shared\Domain\CursorText;

/**
 * The position after a history entry in the order (occurred_at descending, id descending): the keyset of the stock
 * history. Handed out as opaque text (CursorText) of a JSON object `{"t": time, "i": id}`, with the time in
 * microseconds.
 */
final readonly class StockHistoryCursor
{
    private function __construct(
        public \DateTimeImmutable $occurredAt,
        public string $id,
    ) {
    }

    public static function after(StockHistoryItem $item): self
    {
        return new self($item->occurredAt, $item->id);
    }

    /**
     * @throws InvalidStockHistoryCursor
     */
    public static function decode(string $text): self
    {
        $data = CursorText::decode($text, ['t', 'i']) ?? throw new InvalidStockHistoryCursor();
        $occurredAt = CursorText::decodeMoment($data['t'], CursorText::MICROSECONDS);
        if (null === $occurredAt || !CursorText::isUuid($data['i'])) {
            throw new InvalidStockHistoryCursor();
        }

        return new self($occurredAt, $data['i']);
    }

    public function encode(): string
    {
        return CursorText::encode(['t' => CursorText::moment($this->occurredAt, CursorText::MICROSECONDS), 'i' => $this->id]);
    }
}
