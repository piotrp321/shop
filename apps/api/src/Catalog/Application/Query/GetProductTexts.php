<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The stored texts of the given products (drafts too), for a page of the CSV export of the product list. A product
 * that does not exist is left out. Ids that are no ids are left out too.
 */
final readonly class GetProductTexts
{
    /** The most products of one query: a page of the export. */
    public const int MAX_IDS = 100;

    /**
     * @param list<string> $productIds at most MAX_IDS
     */
    public function __construct(public array $productIds)
    {
    }
}
