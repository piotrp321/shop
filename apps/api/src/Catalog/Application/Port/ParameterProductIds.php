<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/**
 * The products with a parameter, as the database has them: the index knows only the filterable parameters, and a
 * parameter that has just become filterable is not there yet. The products are scanned in the order of their ids.
 */
interface ParameterProductIds
{
    /**
     * The next $scan products after $afterId, of which those with the parameter, at most $limit of them: the scan
     * stops before the product of the next match.
     *
     * @param string      $parameterKey the comparison key of the name (ProductParameter::keyOfName())
     * @param string|null $afterId      the last id scanned before; null for the first page
     *
     * @return array{list<string>, string|null} the ids with the parameter, ascending, and the last id scanned (null when
     *                                          there was none left)
     */
    public function after(string $parameterKey, ?string $afterId, int $scan, int $limit): array;
}
