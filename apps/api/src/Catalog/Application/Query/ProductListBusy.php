<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Shared\Domain\Exception\TryAgainLater;

/**
 * The index of the search cannot answer the product list and the database has no free place for the fallback (at most two
 * queries at once for the whole API, docs/features/admin-queries/spec.md, D14): the list is refused, not queued.
 */
final class ProductListBusy extends \RuntimeException implements TryAgainLater
{
    private const int RETRY_AFTER_SECONDS = 5;

    public function __construct()
    {
        parent::__construct('Lista produktów jest chwilowo przeciążona. Spróbuj ponownie za chwilę.');
    }

    public function retryAfterSeconds(): int
    {
        return self::RETRY_AFTER_SECONDS;
    }
}
