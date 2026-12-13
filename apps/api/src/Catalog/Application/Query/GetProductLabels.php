<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The current names and main images (in the `thumbnail` size) of 1 to 100 products, drafts too, for the lists of other
 * modules in the panel. Answers array<string, ProductLabel> by the product id in lower case; a product that does not
 * exist is left out. Without `thumbnails` (an export, which shows names only) no image URL is signed.
 */
final readonly class GetProductLabels
{
    public const int MAX_PRODUCTS = 100;

    /**
     * @param list<string> $productIds product UUIDs
     */
    public function __construct(public array $productIds, public bool $thumbnails = true)
    {
    }
}
