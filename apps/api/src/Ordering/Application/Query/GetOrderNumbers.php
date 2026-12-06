<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

/**
 * The numbers of up to MAX_ORDERS orders by their ids, for the refunds of payments in the panel (Payment shows the
 * order of each payment). The answer maps the id of each known order to its number; an unknown order or an id that is
 * no UUID in its stored form (lower case) is left out. The answer holds nothing but the numbers, so no access is
 * checked: the caller checks its own.
 */
final readonly class GetOrderNumbers
{
    public const int MAX_ORDERS = 100;

    /**
     * @param list<string> $orderIds
     */
    public function __construct(public array $orderIds)
    {
    }
}
