<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Exception\NotFound;

/**
 * No such review (also for an id that is no UUID), or a product id that is no UUID.
 */
final class ReviewNotFound extends \DomainException implements NotFound
{
    public function __construct(string $message = 'Nie znaleziono opinii.')
    {
        parent::__construct($message);
    }

    public static function product(): self
    {
        return new self('Nie znaleziono produktu.');
    }
}
