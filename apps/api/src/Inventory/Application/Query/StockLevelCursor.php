<?php

declare(strict_types=1);

namespace App\Inventory\Application\Query;

use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Domain\Stock\AvailabilityLevel;
use App\Inventory\Domain\Stock\ProductId;
use App\Shared\Domain\CursorText;

/**
 * The position after a product in the stock list of a level: the products of a level come in ascending order of their
 * ids. Handed out as opaque text (CursorText) of a JSON object `{"l": the level, "p": the product id}`;
 * a cursor of one level (or of the list by name) is no cursor of another.
 */
final readonly class StockLevelCursor
{
    private function __construct(
        public AvailabilityLevel $level,
        public ProductId $productId,
    ) {
    }

    public static function after(AvailabilityLevel $level, ProductId $productId): self
    {
        return new self($level, $productId);
    }

    /**
     * @throws InvalidStockListCursor also for a cursor of another level
     */
    public static function decode(string $text, AvailabilityLevel $level): self
    {
        $data = CursorText::decode($text, ['l', 'p']) ?? throw new InvalidStockListCursor();
        if ($level->value !== $data['l'] || !CursorText::isUuid($data['p'])) {
            throw new InvalidStockListCursor();
        }

        return new self($level, ProductId::fromString($data['p']));
    }

    public function encode(): string
    {
        return CursorText::encode(['l' => $this->level->value, 'p' => $this->productId->toString()]);
    }
}
