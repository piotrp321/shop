<?php

declare(strict_types=1);

namespace App\Inventory\Application\Port;

/**
 * The first image of a product in the `thumbnail` size, as Catalog signs it: the alternative text and the URLs by output
 * format (the file extension), widths ascending.
 */
final readonly class ProductThumbnail
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants
     */
    public function __construct(public string $alt, public array $variants)
    {
    }
}
