<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * A product as the lists of other modules in the panel show it: the current name and the main image in the
 * `thumbnail` size (null for a product without images).
 */
final readonly class ProductLabel
{
    public function __construct(public string $name, public ?ImageView $thumbnail)
    {
    }
}
