<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Search;

use App\Catalog\Application\Search\SearchIndexError;

/**
 * The sort key of a product name in the index (field `name_order`, docs/features/admin-queries/spec.md, D11): the hex
 * of the ICU sort key of the locale `und-u-ka-shifted`, `00`, then the hex of the UTF-8 bytes of the name. Sorted as bytes it
 * gives the order of `ORDER BY name` of PostgreSQL with the glibc collation of the database image (en_US.utf8): the
 * collation `shifted` lets spaces and punctuation count at the last level like glibc does, and the bytes of the name
 * after the key break the ties like the byte comparison PostgreSQL makes of names that the collation calls equal. The
 * `00` is the terminator that every ICU key ends with and PHP cuts off: the key of one name can be a proper prefix of the
 * key of another (a difference at the last level), and without the terminator the bytes of the first name would be
 * compared with the rest of the second key. No byte of the key itself is 00.
 * A test against the database ({@see \App\Tests\Integration\Catalog\Search\SharedIndexCorpusTest}) breaks when the
 * glibc of the image or the ICU of PHP changes this.
 */
final class ProductNameOrder
{
    private static ?\Collator $collator = null;

    private function __construct()
    {
    }

    /**
     * @throws SearchIndexError when ICU cannot make a sort key of the name
     */
    public static function of(string $name): string
    {
        $collator = self::$collator ??= new \Collator('und-u-ka-shifted');
        /** @var string|false $key false when the name is not valid UTF-8 */
        $key = $collator->getSortKey($name);
        if (false === $key) {
            throw new SearchIndexError(\sprintf('ICU could not make a sort key of the name of a product: %s', $collator->getErrorMessage()));
        }

        return self::compose($key, $name);
    }

    /**
     * @param string $sortKey the ICU sort key as PHP returns it (the terminating NUL cut off)
     */
    public static function compose(string $sortKey, string $name): string
    {
        return bin2hex($sortKey).'00'.bin2hex($name);
    }
}
