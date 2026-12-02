<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Shared\Domain\Exception\TryAgainLater;

/**
 * The search cannot answer the product list of the store now: the index is unreachable, too slow, refuses the query, or
 * no search place of the pod is free (docs/features/overload-protection/spec.md, R1, R2). A 503 with `Retry-After`; the
 * cause is in the event `search_unavailable` of the log, never in the answer.
 */
final class ProductListUnavailable extends \RuntimeException implements TryAgainLater
{
    private const int RETRY_AFTER_SECONDS = 5;

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Lista produktów jest chwilowo niedostępna. Spróbuj ponownie za chwilę.', 0, $previous);
    }

    public function retryAfterSeconds(): int
    {
        return self::RETRY_AFTER_SECONDS;
    }
}
