<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Shared\Domain\Exception\TryAgainLater;

/**
 * Every panel place of the pod is taken by an expensive list (the order list or the customer list with a search phrase,
 * docs/features/overload-protection/spec.md, R4): the list is refused at once, not queued.
 */
final class BackofficeListBusy extends \RuntimeException implements TryAgainLater
{
    private const int RETRY_AFTER_SECONDS = 5;

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Lista jest chwilowo przeciążona. Spróbuj ponownie za chwilę.', 0, $previous);
    }

    public function retryAfterSeconds(): int
    {
        return self::RETRY_AFTER_SECONDS;
    }
}
