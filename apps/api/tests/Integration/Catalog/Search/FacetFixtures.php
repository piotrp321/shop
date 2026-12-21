<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductDocument;
use App\Catalog\Application\Search\ProductSearchCriteria;
use App\Catalog\Application\Search\VariantDocument;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Infrastructure\Search\ProductIndexDefinition;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Deterministic product sets for the facet tests and a brute-force model of the facets in the spec, computed in
 * PHP from the documents (no Elasticsearch): the expected answer the real aggregations are compared with.
 */
final class FacetFixtures
{
    public const int MAX_AXES = 10;
    public const int MAX_VALUES = 30;

    /**
     * @param array<string, string> $options axis => value
     */
    public static function variant(array $options, ?int $gross, bool $purchasable): VariantDocument
    {
        $axes = array_map(strval(...), array_keys($options));

        return new VariantDocument(
            $gross,
            $purchasable,
            array_map(static fn (string $axis, string $value): string => $axis.VariantDocument::OPTION_SEPARATOR.$value, $axes, $options),
        );
    }

    /**
     * @param list<VariantDocument> $variants
     */
    public static function product(string $key, array $variants): ProductDocument
    {
        // The index keeps the id of a product as a UUID (the tie-break of the listing); the key names the product.
        $id = substr_replace(substr_replace(substr_replace(substr_replace(md5($key), '-', 8, 0), '-', 13, 0), '-', 18, 0), '-', 23, 0);
        $buyable = array_filter(array_map(static fn (VariantDocument $v): ?int => $v->purchasable ? $v->gross : null, $variants), static fn (?int $gross): bool => null !== $gross);

        return new ProductDocument(
            $id,
            1,
            'Produkt '.$key,
            crc32($key),
            'Opis',
            'c',
            'c',
            ['c'],
            ['c'],
            null,
            [],
            $variants,
            [] === $buyable ? null : min($buyable),
            ProductStatus::Published,
        );
    }

    /**
     * Products for the price windows of the facets (the options counted from the tokens, less the products with a buyable
     * price outside the window): variants on both sides of a window, wholly inside, one that cannot be bought in the
     * window, two axes, and axes whose names look like tokens (`@x`, `x@`, a name beginning with the one of another).
     *
     * @return list<ProductDocument>
     */
    public static function priceEdges(): array
    {
        $size = static fn (string $value, ?int $gross, bool $purchasable = true): VariantDocument => self::variant(['Rozmiar' => $value], $gross, $purchasable);

        return [
            self::product('both-sides', [$size('S', 1000), $size('M', 5000), $size('L', 9000)]),
            self::product('inside', [$size('S', 5000), $size('M', 5500)]),
            self::product('inside-too', [$size('M', 5200), $size('XL', 5300)]),
            self::product('unbuyable-in-window', [$size('S', 5000), $size('M', 5200, false), $size('L', 9000)]),
            self::product('unbuyable-only', [$size('S', 5000, false), $size('M', 5100, false)]),
            self::product('buyable-without-a-price', [$size('S', 5000), $size('XL', null)]),
            self::product('below-only', [$size('S', 1000), $size('XL', 2000)]),
            self::product('above-only', [$size('M', 9000), $size('L', 9500)]),
            self::product('same-price-out-of-window-twice', [$size('S', 9000), $size('M', 9000), $size('L', 5000)]),
            self::product('two-axes', [
                self::variant(['Kolor' => 'czerwony', 'Rozmiar' => 'S'], 1000, true),
                self::variant(['Kolor' => 'czerwony', 'Rozmiar' => 'M'], 5000, true),
                self::variant(['Kolor' => 'zielony', 'Rozmiar' => 'M'], 9000, true),
                self::variant(['Kolor' => 'zielony', 'Rozmiar' => 'S'], 5400, false),
            ]),
            self::product('odd-axes', [
                self::variant(['@x' => 'v1'], 5000, true),
                self::variant(['@x' => 'v2'], 9000, true),
            ]),
            self::product('odd-axes-2', [
                self::variant(['x@' => 'v1'], 5000, true),
                self::variant(['x@' => 'v2'], 9000, true),
            ]),
            self::product('unicode', [
                self::variant(['Długość' => 'łódź'], 5000, true),
                self::variant(['Długość' => 'żółć'], 1000, true),
            ]),
        ];
    }

    /**
     * 80 products with 13 variants each: axes B01..B12 with 40 values (every pair on two products, 480 pairs) and the
     * axis "Alfa" (on all products, 80 values with one product each). Alfa is the first of the ten axes by name
     * among equals, and its values are rarer than every value of the B axes.
     *
     * @return list<ProductDocument>
     */
    public static function manyAxes(): array
    {
        $products = [];
        for ($p = 0; $p < 80; ++$p) {
            $variants = [];
            for ($axis = 1; $axis <= 12; ++$axis) {
                $variants[] = self::variant([\sprintf('B%02d', $axis) => \sprintf('v%02d', $p % 40 + 1)], 1000, true);
            }
            $variants[] = self::variant(['Alfa' => \sprintf('t%02d', $p + 1)], 1000, true);
            $products[] = self::product(\sprintf('m%03d', $p), $variants);
        }

        return $products;
    }

    /**
     * 10 products with five variants each (two axes per variant, a variant has two options at most) carrying the axes
     * A01..A10 (10 products and 10 pairs per axis) and 5 products with four variants each carrying the axis "Zeta"
     * (5 products, but 20 pairs). By products Zeta is the eleventh axis and is cut off, by the count of nested pairs it
     * would be the first and push A10 out.
     *
     * @return list<ProductDocument>
     */
    public static function axisWithManyVariantsOnFewProducts(): array
    {
        $products = [];
        for ($p = 1; $p <= 10; ++$p) {
            $variants = [];
            for ($pair = 0; $pair < 5; ++$pair) {
                $variants[] = self::variant([
                    \sprintf('A%02d', 2 * $pair + 1) => \sprintf('a%d', $p),
                    \sprintf('A%02d', 2 * $pair + 2) => \sprintf('a%d', $p),
                ], 1000, true);
            }
            $products[] = self::product(\sprintf('a%02d', $p), $variants);
        }
        for ($p = 1; $p <= 5; ++$p) {
            $variants = [];
            for ($v = 1; $v <= 4; ++$v) {
                $variants[] = self::variant(['Zeta' => \sprintf('z%d%d', $p, $v)], 1000, true);
            }
            $products[] = self::product(\sprintf('z%02d', $p), $variants);
        }

        return $products;
    }

    /**
     * One axis "Rozmiar" with 31 values "v01".."v31" on two products each (one variant per product) and the value
     * "zzz" on one product with three variants (1 product, 3 pairs; the variants differ in a second axis "Wersja", the
     * options of the variants of a product are different). By products "zzz" is the last of 32 values and is cut off
     * (with "v31"), by the count of nested pairs it would be the first and push "v30" out.
     *
     * @return list<ProductDocument>
     */
    public static function valueWithManyVariantsOnOneProduct(): array
    {
        $products = [];
        for ($p = 0; $p < 62; ++$p) {
            $products[] = self::product(\sprintf('v%02d', $p), [self::variant(['Rozmiar' => \sprintf('v%02d', intdiv($p, 2) + 1)], 1000, true)]);
        }
        $products[] = self::product('zzz', array_map(static fn (int $version): VariantDocument => self::variant(['Rozmiar' => 'zzz', 'Wersja' => 'w'.$version], 1000, true), [1, 2, 3]));

        return $products;
    }

    /**
     * A skewed random set: 10 axes with 45 values each (common values first), products with 3-5 axes (all have Kolor and
     * Rozmiar) and 1-6 variants of 1-2 axis values (6 in 10 with Kolor and Rozmiar; a variant has two options at most, the
     * options of the variants of a product are different), a price on 90% of the variants, 60% of the priced ones
     * buyable.
     *
     * @return list<ProductDocument>
     */
    public static function random(int $count = 400, int $seed = 20_261_106): array
    {
        // An own engine, not the global one (mt_srand): code outside the test that draws from the global generator
        // meanwhile would change the set. The same sequence as mt_srand() and mt_rand().
        $random = new Randomizer(new Mt19937($seed));
        $axes = ['Kolor', 'Rozmiar', 'Materiał', 'Długość', 'Waga', 'Pojemność', 'Wzór', 'Sezon', 'Płeć', 'Marka'];
        $value = static fn (string $axis): string => \sprintf('%s %02d', $axis, (int) floor(45 * ($random->nextInt() / mt_getrandmax()) ** 2.5) + 1);

        $products = [];
        for ($p = 0; $p < $count; ++$p) {
            // Every product has Kolor and Rozmiar, so conditions on two axes (with a price and availability) have matches.
            $others = \array_slice($axes, 2);
            $others = $random->shuffleArray($others);
            $own = ['Kolor', 'Rozmiar', ...\array_slice($others, 0, $random->getInt(1, 3))];
            $variants = [];
            $tuples = [];
            // Every variant of a product has a value of every axis of the product (ProductDocumentBuilder gives them one
            // list of axes).
            if ($random->getInt(1, 10) <= 6) {
                $chosen = ['Kolor', 'Rozmiar'];
            } else {
                $chosen = $own;
                $chosen = $random->shuffleArray($chosen);
                $chosen = \array_slice($chosen, 0, $random->getInt(1, 2));
            }
            for ($v = $random->getInt(1, 6); $v > 0; --$v) {
                $options = [];
                foreach ($chosen as $axis) {
                    $options[$axis] = $value($axis);
                }
                if (isset($tuples[json_encode($options, \JSON_THROW_ON_ERROR)])) {
                    continue;
                }
                $tuples[json_encode($options, \JSON_THROW_ON_ERROR)] = true;
                $priced = $random->getInt(1, 10) > 1;
                $variants[] = self::variant($options, $priced ? $random->getInt(50, 300) * 100 : null, $priced && $random->getInt(1, 10) <= 6);
            }
            $products[] = self::product(\sprintf('r%04d', $p), $variants);
        }

        return $products;
    }

    /**
     * The index bulk body of the documents.
     *
     * @param list<ProductDocument> $documents
     *
     * @return list<array<string, mixed>>
     */
    public static function bulk(array $documents): array
    {
        $body = [];
        foreach ($documents as $document) {
            $body[] = ['index' => ['_id' => $document->id]];
            $body[] = ProductIndexDefinition::source($document);
        }

        return $body;
    }

    /**
     * The facets of the spec, by brute force.
     *
     * @param list<ProductDocument> $documents
     *
     * @return array{total: int, available: int, price: array{int, int}|null, options: list<array{string, list<array{string, int}>}>}
     */
    public static function expected(array $documents, ProductSearchCriteria $criteria): array
    {
        $selected = array_map(strval(...), array_keys($criteria->options));
        $total = 0;
        $available = 0;
        $price = null;
        /** @var array<string, array<string, int>> $free axis => value => products */
        $free = [];
        /** @var array<string, array<string, int>> $own axis => value => products, without the condition on the axis */
        $own = [];
        /** @var array<string, int> $axisProducts */
        $axisProducts = [];

        foreach ($documents as $document) {
            $matchesAll = false;
            $availableMatch = false;
            $freeValues = [];
            $ownValues = [];
            foreach ($document->variants as $variant) {
                if (self::matches($variant, $criteria)) {
                    $matchesAll = true;
                    foreach (self::pairs($variant) as [$axis, $value]) {
                        $freeValues[$axis][$value] = true;
                    }
                }
                if (self::matches($variant, $criteria, forceAvailable: true)) {
                    $availableMatch = true;
                }
                if (null !== $variant->gross && self::matches($variant, $criteria, withPrice: false, forceAvailable: true)) {
                    $price = null === $price ? [$variant->gross, $variant->gross] : [min($price[0], $variant->gross), max($price[1], $variant->gross)];
                }
                foreach ($selected as $axis) {
                    if (self::matches($variant, $criteria, exceptAxis: $axis)) {
                        foreach (self::pairs($variant) as [$pairAxis, $value]) {
                            if ($pairAxis === $axis) {
                                $ownValues[$axis][$value] = true;
                            }
                        }
                    }
                }
            }
            $total += $matchesAll ? 1 : 0;
            $available += $availableMatch ? 1 : 0;
            foreach ($freeValues as $axis => $values) {
                $axis = (string) $axis;
                if (\in_array($axis, $selected, true)) {
                    continue;
                }
                $axisProducts[$axis] = ($axisProducts[$axis] ?? 0) + 1;
                foreach (array_keys($values) as $value) {
                    $free[$axis][(string) $value] = ($free[$axis][(string) $value] ?? 0) + 1;
                }
            }
            foreach ($ownValues as $axis => $values) {
                foreach (array_keys($values) as $value) {
                    $own[(string) $axis][(string) $value] = ($own[(string) $axis][(string) $value] ?? 0) + 1;
                }
            }
        }

        // The ten unselected axes with most products, then every selected axis (all of them have `total` products).
        $ranked = array_keys($axisProducts);
        usort($ranked, static fn (string $a, string $b): int => $axisProducts[$b] <=> $axisProducts[$a] ?: strcmp($a, $b));
        $axes = \array_slice($ranked, 0, self::MAX_AXES);
        foreach ($selected as $axis) {
            $axes[] = $axis;
            $axisProducts[$axis] = $total;
        }
        usort($axes, static fn (string $a, string $b): int => $axisProducts[$b] <=> $axisProducts[$a] ?: strcmp($a, $b));

        $options = [];
        foreach ($axes as $axis) {
            $counts = \in_array($axis, $selected, true) ? ($own[$axis] ?? []) : $free[$axis];
            $chosen = array_map(strval(...), $criteria->options[$axis] ?? []);
            foreach ($chosen as $value) {
                $counts[$value] ??= 0;
            }
            $list = [];
            foreach ($counts as $value => $count) {
                $list[] = [(string) $value, $count];
            }
            usort($list, static fn (array $a, array $b): int => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));
            $kept = \array_slice($list, 0, self::MAX_VALUES);
            foreach (\array_slice($list, self::MAX_VALUES) as $entry) {
                if (\in_array($entry[0], $chosen, true)) {
                    $kept[] = $entry;
                }
            }
            $options[] = [$axis, $kept];
        }

        return ['total' => $total, 'available' => $available, 'price' => $price, 'options' => $options];
    }

    /**
     * @return list<array{string, string}> axis, value
     */
    private static function pairs(VariantDocument $variant): array
    {
        return array_map(static function (string $option): array {
            [$axis, $value] = explode(VariantDocument::OPTION_SEPARATOR, $option, 2);

            return [$axis, $value];
        }, $variant->options);
    }

    private static function matches(VariantDocument $variant, ProductSearchCriteria $criteria, ?string $exceptAxis = null, bool $withPrice = true, bool $forceAvailable = false): bool
    {
        foreach ($criteria->options as $axis => $values) {
            $axis = (string) $axis;
            if ($axis === $exceptAxis) {
                continue;
            }
            $has = false;
            foreach ($values as $value) {
                $has = $has || \in_array($axis.VariantDocument::OPTION_SEPARATOR.$value, $variant->options, true);
            }
            if (!$has) {
                return false;
            }
        }
        $priced = $withPrice && (null !== $criteria->priceMin || null !== $criteria->priceMax);
        if ($priced && (null === $variant->gross || $variant->gross < ($criteria->priceMin ?? \PHP_INT_MIN) || $variant->gross > ($criteria->priceMax ?? \PHP_INT_MAX))) {
            return false;
        }

        return !($forceAvailable || $criteria->availableOnly || $priced) || $variant->purchasable;
    }
}
