<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Product;

use App\Shared\Domain\CodeText;

/**
 * The code of a product (CSV-TRANSFER, K1, K2): the key of a product in the files of export and import, by the rule of
 * CodeText, given at creation and never changed. A product created without one gets the code of its id. Unique among
 * all the products: the unique index of the table decides.
 */
final readonly class ProductCode
{
    private function __construct(private string $value)
    {
    }

    /**
     * @return self|null null for a text without a visible character: the code comes from the id
     *
     * @throws \InvalidArgumentException
     */
    public static function optional(string $text): ?self
    {
        $value = CodeText::optional($text, 'ProductCode');

        return null === $value ? null : new self($value);
    }

    /**
     * The 32 hexadecimal digits of the id in capitals: it follows the rule and fits in its 40 characters.
     */
    public static function ofId(ProductId $id): self
    {
        return new self(strtoupper(str_replace('-', '', $id->toString())));
    }

    /**
     * A code as stored, without the rule; only a write goes through optional().
     */
    public static function stored(string $value): self
    {
        return new self($value);
    }

    /**
     * Whether the code has the form of the code of an id (32 hexadecimal digits), so it may be the code a stored product
     * without one reads as until the backfill reaches it (CSV-TRANSFER, K3).
     */
    public function hasTheFormOfAnId(): bool
    {
        return 1 === preg_match('/^[0-9A-F]{32}$/D', $this->value);
    }

    public function value(): string
    {
        return $this->value;
    }
}
