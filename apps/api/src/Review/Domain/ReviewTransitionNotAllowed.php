<?php

declare(strict_types=1);

namespace App\Review\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The decision does not change the review: an approved review approved again, a rejected one rejected again.
 */
final class ReviewTransitionNotAllowed extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/review-transition-not-allowed';

    public function __construct(ReviewStatus $status)
    {
        parent::__construct(ReviewStatus::Approved === $status ? 'Ta opinia jest już opublikowana.' : 'Ta opinia jest już odrzucona.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
