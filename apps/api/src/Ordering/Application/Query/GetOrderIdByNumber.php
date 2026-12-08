<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The id of an order by its number (`R-100001`), for the search of the invoice list of the panel; null for an unknown
 * number. The answer holds nothing but the id, so no access is checked: the caller checks its own.
 */
final readonly class GetOrderIdByNumber
{
    public function __construct(public string $number)
    {
    }
}
