<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Product;

use App\Shared\Domain\CodeText;

/**
 * The optional SKU of a variant, the code the seller gives it, by the rule of CodeText. Unique among all the variants of all
 * the products: the handler asks before the write, the unique index of the table decides.
 */
final readonly class Sku
{
    public const int MAX_LENGTH = CodeText::MAX_LENGTH;

    private function __construct(private string $value)
    {
    }

    /**
     * @return self|null null for a text without a visible character: the variant has no SKU
     *
     * @throws \InvalidArgumentException
     */
    public static function optional(string $text): ?self
    {
        $value = CodeText::optional($text, 'Sku');

        return null === $value ? null : new self($value);
    }

    /**
     * A SKU as stored, without the rule (spec api-input-contract, E7); only a write goes through optional().
     */
    public static function stored(string $value): self
    {
        return new self($value);
    }

    public function value(): string
    {
        return $this->value;
    }
}
