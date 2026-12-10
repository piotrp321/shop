<?php

declare(strict_types=1);

namespace App\Catalog\Application\Address;

use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The slug of the address of a product (docs/features/storefront-urls/spec.md, "Slug produktu"): worked out from the
 * current name on every read, never stored. The only implementation: the API gives it in its answers and the sitemap
 * uses it, the fronts only put the address together.
 */
final class ProductSlug
{
    /** The slug of a name without a letter or a digit. */
    public const string FALLBACK = 'produkt';

    private static ?AsciiSlugger $slugger = null;

    /**
     * Lower case, Polish and other letters transliterated to ASCII, words joined by single dashes, no other character.
     */
    public static function of(string $name): string
    {
        $slug = (self::$slugger ??= new AsciiSlugger('pl'))->slug($name)->lower()->toString();

        return '' === $slug ? self::FALLBACK : $slug;
    }
}
