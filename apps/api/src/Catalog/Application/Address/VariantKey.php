<?php

declare(strict_types=1);

namespace App\Catalog\Application\Address;

use App\Catalog\Domain\Product\VariantValues;

/**
 * The key of a variant, `<slug of the product name>/<slug of the label>` (the default variant: `<slug>/standard`),
 * that the demo data patterns (fixtures/prices.yaml, fixtures/stock.yaml) and the demo variant ids are built from. The
 * only place that writes it; the slug of the name is the one of the address of the product (ProductSlug), computed,
 * never stored.
 */
final class VariantKey
{
    private const string DEFAULT_VARIANT = 'standard';

    private function __construct()
    {
    }

    public static function of(string $productName, VariantValues $values): string
    {
        $label = $values->label();

        return ProductSlug::of($productName).'/'.('' === $label ? self::DEFAULT_VARIANT : ProductSlug::of($label));
    }
}
