<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Shared\Domain\Exception\TryAgainLater;

/**
 * The product list of the panel was asked for a filter or a sort only the search index has (the offer, the brand, the
 * price) while the index cannot answer: the database fallback has none of them, so a 503 with `Retry-After` instead
 * of a page that silently ignores them.
 */
final class BackofficeOfferFilterUnavailable extends \RuntimeException implements TryAgainLater
{
    private const int RETRY_AFTER_SECONDS = 5;

    public function __construct()
    {
        parent::__construct('Filtry dostępności, ceny i marki oraz sortowanie po cenie są chwilowo niedostępne. Spróbuj ponownie za chwilę albo wyczyść te filtry.');
    }

    public function retryAfterSeconds(): int
    {
        return self::RETRY_AFTER_SECONDS;
    }
}
