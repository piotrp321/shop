<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The list has a name with the same comparison key (case and white space aside).
 */
final class FilterableParameterExists extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/filterable-parameter-exists';

    public function __construct()
    {
        parent::__construct('Ten parametr jest już na liście filtrowalnych.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
