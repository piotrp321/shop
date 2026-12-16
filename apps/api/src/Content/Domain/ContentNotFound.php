<?php

declare(strict_types=1);

namespace App\Content\Domain;

use App\Shared\Domain\Exception\NotFound;

final class ContentNotFound extends \DomainException implements NotFound
{
    public static function banner(): self
    {
        return new self('Baner nie istnieje.');
    }

    public static function section(): self
    {
        return new self('Sekcja strony głównej nie istnieje.');
    }

    public static function page(): self
    {
        return new self('Strona nie istnieje.');
    }
}
