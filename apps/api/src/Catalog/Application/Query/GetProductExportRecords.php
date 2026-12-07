<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The stored state of the given products (drafts too) in the shape of the product file (docs/features/csv-transfer/spec.md,
 * I5), for a page of the export of products. Answered with a list of {@see ProductExportRecord} in the order of the ids; a
 * product the database no longer has, an id that is no id and a repeated id are left out.
 */
final readonly class GetProductExportRecords
{
    /** The most products of one query: a page of the export. */
    public const int MAX_IDS = 1000;

    /**
     * @param list<string> $productIds at most MAX_IDS
     */
    public function __construct(public array $productIds)
    {
    }
}
