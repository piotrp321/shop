<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

use App\Pricing\Application\Query\PromotionCursor;
use App\Shared\Domain\BoundedCount;

/**
 * The promotions for the list of the panel, newest start first, and for its export.
 */
interface PromotionReader
{
    /**
     * @param PromotionFilter $filter only the promotions in the status at now, of the type and with the part of the name
     *
     * @return list<ListedPromotion> ordered by start descending, then id, after the cursor; at most $limit
     */
    public function page(PromotionFilter $filter, \DateTimeImmutable $now, ?PromotionCursor $after, int $limit): array;

    /**
     * How many promotions match the filter at now, whatever the cursor of a page: counted up to 10 000 (at most
     * 10 001 rows are read), never the whole table.
     */
    public function count(PromotionFilter $filter, \DateTimeImmutable $now): BoundedCount;

    /**
     * The promotions of the export of the list: by id, created at or before the start of the job, matching the filter at it.
     *
     * @param string|null $afterId the id of the last promotion of the previous page
     *
     * @return list<ListedPromotion> ordered by id, after $afterId; at most $limit
     */
    public function exportPage(PromotionFilter $filter, \DateTimeImmutable $startedAt, ?string $afterId, int $limit): array;
}
