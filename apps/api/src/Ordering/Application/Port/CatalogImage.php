<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The main image of the product of a variant as Catalog signs it now: the alternative text and the URLs by output
 * format (the file extension), widths ascending.
 */
final readonly class CatalogImage
{
    /**
     * @param array<string, list<array{width: int, url: string}>> $variants
     */
    public function __construct(
        public string $alt,
        public array $variants,
    ) {
    }
}
