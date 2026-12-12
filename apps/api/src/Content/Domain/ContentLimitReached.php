<?php

declare(strict_types=1);

namespace App\Content\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * A banner or a section of the home page would be one too many (Banner::MAX, HomeSection::MAX). Nothing is deleted:
 * the staff member changes an existing one.
 */
final class ContentLimitReached extends \DomainException implements Conflict
{
    public static function banners(): self
    {
        return new self(\sprintf('Banerów może być najwyżej %d. Zmień istniejący baner.', Banner::MAX));
    }

    public static function sections(): self
    {
        return new self(\sprintf('Sekcji strony głównej może być najwyżej %d. Zmień istniejącą sekcję.', HomeSection::MAX));
    }
}
