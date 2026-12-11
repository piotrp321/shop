<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The customer has no delivered order with the product, so may not review it (D3).
 */
final class ReviewNotAllowed extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/review-not-allowed';

    public function __construct()
    {
        parent::__construct('Opinię może wystawić klient, któremu dostarczono ten produkt.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
