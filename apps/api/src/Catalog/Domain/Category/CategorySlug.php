<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Category;

/**
 * The address segment of a category: lower case a-z and digits in words joined by single dashes, 1 to 60
 * characters, not digits alone (a segment of digits is the number of a page of a listing). Unique among the siblings
 * of the category, not globally. A root category cannot take a segment the store uses itself
 * (docs/features/storefront-urls/spec.md, "Kategorie").
 */
final readonly class CategorySlug
{
    /**
     * The top-level routes of the store (apps/store/app) that have the format of a slug; the VCL (page_recv) keeps the
     * same list out of the cache of listings.
     */
    public const array RESERVED_AT_ROOT = ['api', 'auth', 'cart', 'checkout', 'dostawa-i-platnosci', 'konto', 'kontakt', 'o-demo', 'polityka-prywatnosci', 'regulamin', 'sitemaps', 'szukaj', 'ulubione', 'zamowienie', 'zwroty-i-reklamacje'];

    private const int MAX_LENGTH = 60;
    private const string PATTERN = '/^(?![0-9]+$)[a-z0-9]+(-[a-z0-9]+)*$/D';
    /** The address of a product: `p<public id>-<slug>`. */
    private const string PRODUCT_ADDRESS = '/^p[0-9]+(-|$)/';

    public function __construct(private string $value)
    {
        if (\strlen($value) > self::MAX_LENGTH || 1 !== preg_match(self::PATTERN, $value)) {
            throw new \InvalidArgumentException('CategorySlug is invalid.');
        }
    }

    public function value(): string
    {
        return $this->value;
    }

    /**
     * Whether a root category with this slug would take an address of the store: a product address or a route of
     * the store.
     */
    public function isReservedAtRoot(): bool
    {
        return \in_array($this->value, self::RESERVED_AT_ROOT, true) || 1 === preg_match(self::PRODUCT_ADDRESS, $this->value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
