<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The request is accepted or rejected already; the decision is final.
 */
final class ReturnRequestAlreadyDecided extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/return-request-decided';

    public function __construct()
    {
        parent::__construct('To zgłoszenie zostało już rozpatrzone.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
