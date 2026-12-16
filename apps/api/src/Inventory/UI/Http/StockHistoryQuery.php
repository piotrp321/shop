<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Inventory\Application\Query\GetStockHistory;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/admin/variants/{variantId}/stock-history. The violation messages never contain the
 * submitted value.
 */
final class StockHistoryQuery
{
    /** Longer than any cursor the API hands out (a time and a UUID in JSON and base64url). */
    public const int MAX_CURSOR_LENGTH = 2048;
    public const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    public function __construct(
        #[Assert\Length(min: 1, max: self::MAX_CURSOR_LENGTH)]
        public readonly ?string $after = null,
    ) {
    }

    // Set after the constructor, as ListProductsQuery::$perPage: a value that is no int ("1.5") is a type error at the
    // field, not a raw string handed to an int constructor parameter.
    #[Assert\Range(min: 1, max: GetStockHistory::MAX_PER_PAGE)]
    public int $perPage = GetStockHistory::DEFAULT_PER_PAGE;
}
