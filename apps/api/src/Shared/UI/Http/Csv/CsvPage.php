<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Csv;

/**
 * One page of a list turned into rows of a CSV export.
 */
final readonly class CsvPage
{
    /**
     * @param list<list<string|int|null>> $rows    the rows of the page (a product with three variants may give three)
     * @param int                         $objects how many objects of the list (products, orders) the page holds: the
     *                                             limit of an export counts them, like the counter of the list does
     * @param string|null                 $next    the cursor of the next page, null on the last one
     */
    public function __construct(
        public array $rows,
        public int $objects,
        public ?string $next,
    ) {
    }
}
