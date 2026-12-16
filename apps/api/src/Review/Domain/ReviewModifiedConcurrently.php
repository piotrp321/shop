<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The review changed since the version the staff member saw, or the first review of a customer was written twice at
 * once.
 */
final class ReviewModifiedConcurrently extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/review-modified-concurrently';

    public function __construct()
    {
        parent::__construct('Opinia została w międzyczasie zmieniona. Odśwież widok.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
