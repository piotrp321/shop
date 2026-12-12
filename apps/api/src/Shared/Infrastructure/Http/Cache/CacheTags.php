<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Cache;

/**
 * The tag dictionary of the xkey tags of Varnish: the only place in the API that builds tag names, so the tags of a
 * response and the tags of an invalidation cannot drift apart. The tags of the store pages are set by the VCL from the
 * address (infra/varnish/default.vcl, docs/features/frontend-cache/spec.md, F7); productPage() and listing() build the
 * same names.
 */
final class CacheTags
{
    /** Every catalog read and every page of the catalog. */
    public const string CATALOG = 'catalog';
    /** Every page of the catalog (the HTML of the store), not the reads of the API. */
    public const string PAGES = 'pages';
    /** The home page of the store (`/`): the banners, sections and featured categories of Content (set by the VCL). */
    public const string HOME = 'home';
    /** Set by the VCL on the files of the sitemap (infra/varnish/default.vcl). */
    public const string SITEMAP = 'sitemap';

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    /** The format of a slug of a category (Shared cannot depend on Catalog); the VCL takes the same one in the address. */
    private const string SLUG = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';
    private const int SLUG_MAX_LENGTH = 200;
    /** The last public number of a product (Catalog's ProductPublicId::MAX, Number.MAX_SAFE_INTEGER). */
    private const int PUBLIC_ID_MAX = 9007199254740991;
    /** Every tag built here: lower-case letters, digits and dashes, and slashes between the slugs of a listing. */
    private const string TAG = '/^[a-z0-9]+(-[a-z0-9]+)*(\/[a-z0-9]+(-[a-z0-9]+)*)*$/D';

    /**
     * Every response that contains data of the product.
     *
     * @throws \InvalidArgumentException when the id is not a UUID
     */
    public static function product(string $productId): string
    {
        if (1 !== preg_match(self::UUID, $productId)) {
            throw new \InvalidArgumentException('A product tag needs the UUID of the product.');
        }

        return 'product-'.strtolower($productId);
    }

    /**
     * The list of the API filtered by the category (ListProductsController).
     *
     * @throws \InvalidArgumentException when the id is not a UUID
     */
    public static function category(string $categoryId): string
    {
        if (1 !== preg_match(self::UUID, $categoryId)) {
            throw new \InvalidArgumentException('A category tag needs the UUID of the category.');
        }

        return 'category-'.strtolower($categoryId);
    }

    /**
     * The HTML of the listing of the category at /<path>, every page and filter of it.
     *
     * @param list<string> $slugs the slugs of the category and its ancestors, from the root
     *
     * @throws \InvalidArgumentException when there is no slug or a slug is not in the format of a slug
     */
    public static function listing(array $slugs): string
    {
        if ([] === $slugs) {
            throw new \InvalidArgumentException('A listing tag needs the path of the category.');
        }
        foreach ($slugs as $slug) {
            if (\strlen($slug) > self::SLUG_MAX_LENGTH || 1 !== preg_match(self::SLUG, $slug)) {
                throw new \InvalidArgumentException('A listing tag needs the slugs of the categories.');
            }
        }

        return 'listing-'.implode('/', $slugs);
    }

    /**
     * The product page (its HTML at every variant of its address /p<publicId>-<slug>) and the 404 of the read of the
     * product by its number. Varnish never stores a 404 of the page (spec frontend-cache, F4), so the tag drops a page of
     * a published product and a 404 of the API that its publication ends.
     *
     * @throws \InvalidArgumentException when the number is not one a product can have (1 to 2^53 - 1)
     */
    public static function productPage(int $publicId): string
    {
        if ($publicId < 1 || $publicId > self::PUBLIC_ID_MAX) {
            throw new \InvalidArgumentException('A product page tag needs the public number of a product.');
        }

        return 'product-page-'.$publicId;
    }

    /**
     * Whether the text has the form of a tag built here; anything else (a space, a line break, an upper-case
     * letter) must never reach a header or a purge.
     */
    public static function isTag(string $tag): bool
    {
        return 1 === preg_match(self::TAG, $tag);
    }
}
