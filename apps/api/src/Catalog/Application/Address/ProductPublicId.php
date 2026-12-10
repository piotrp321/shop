<?php

declare(strict_types=1);

namespace App\Catalog\Application\Address;

/**
 * The public number of a product in the address of its page (docs/features/storefront-urls/spec.md, "Publiczne ID
 * produktu"): given by PostgreSQL on insert (`catalog_product.public_id`), never changed, from 1 to MAX.
 */
final class ProductPublicId
{
    /** The last number of the sequence: Number.MAX_SAFE_INTEGER, exact in JSON, Elasticsearch and TypeScript. */
    public const int MAX = 9007199254740991;

    /** The digits a number of a product can have in a path, without leading zeros. */
    public const string PATTERN = '[1-9][0-9]{0,15}';

    /**
     * The number written in the text, or null when the text is not one a product can have (not digits, a leading zero,
     * above MAX).
     */
    public static function parse(string $text): ?int
    {
        if (1 !== preg_match('/^'.self::PATTERN.'$/D', $text)) {
            return null;
        }
        $number = (int) $text;

        return $number <= self::MAX ? $number : null;
    }
}
