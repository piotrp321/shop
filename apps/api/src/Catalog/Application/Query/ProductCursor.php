<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Domain\Product\ProductId;
use App\Shared\Domain\CursorText;

/**
 * The position after a product in a sort of the product list: (name, id) or (updated_at, id), in the direction of the
 * sort. Handed out as opaque text, base64url without padding of a JSON object `{"s": sort key, "v": name or moment of
 * the last change, "i": id}`, so the order can change without changing the API. A cursor is of the sort it was issued
 * for: with another one it is no cursor (the position would not mean the same).
 */
final readonly class ProductCursor
{
    /** The price of a product without a buyable variant in a cursor of the price sort: last in either direction. */
    public const int NO_PRICE = -1;

    private const int MAX_NAME_LENGTH = 200;

    private function __construct(
        public ProductSort $sort,
        /** For the price sort the "from" price in grosze, {@see NO_PRICE} for a product without one. */
        public string|\DateTimeImmutable|int $value,
        public string $id,
    ) {
    }

    public static function after(BackofficeProduct $product, ProductSort $sort): self
    {
        return new self($sort, match (true) {
            $sort->byUpdatedAt() => $product->updatedAt,
            $sort->byPrice() => $product->fromGross ?? self::NO_PRICE,
            default => $product->name,
        }, $product->id);
    }

    /**
     * @throws InvalidProductCursor also for a cursor of another sort
     */
    public static function decode(string $text, ProductSort $sort): self
    {
        $data = CursorText::decode($text, ['s', 'v', 'i']) ?? throw new InvalidProductCursor();
        $priced = $sort->byPrice() && \is_int($data['v']) && $data['v'] >= self::NO_PRICE;
        if ($sort->value !== $data['s'] || (!\is_string($data['v']) && !$priced) || ($sort->byPrice() && !$priced) || !\is_string($data['i'])) {
            throw new InvalidProductCursor();
        }

        try {
            $id = ProductId::fromString($data['i'])->toString();
        } catch (\InvalidArgumentException) {
            throw new InvalidProductCursor();
        }

        if ($sort->byPrice()) {
            \assert(\is_int($data['v']));

            return new self($sort, $data['v'], $id);
        }
        \assert(\is_string($data['v']));

        return new self($sort, $sort->byUpdatedAt() ? CursorText::decodeMoment($data['v'], CursorText::MICROSECONDS) ?? throw new InvalidProductCursor() : self::decodeName($data['v']), $id);
    }

    public function encode(): string
    {
        $value = $this->value instanceof \DateTimeImmutable ? CursorText::moment($this->value, CursorText::MICROSECONDS) : $this->value;

        return CursorText::encode(['s' => $this->sort->value, 'v' => $value, 'i' => $this->id]);
    }

    /**
     * @throws InvalidProductCursor
     */
    private static function decodeName(string $name): string
    {
        // A name the database cannot store (NUL) or that no product can have (empty, over 200 characters) is no cursor.
        if ('' === $name || mb_strlen($name) > self::MAX_NAME_LENGTH || str_contains($name, "\0")) {
            throw new InvalidProductCursor();
        }

        return $name;
    }
}
