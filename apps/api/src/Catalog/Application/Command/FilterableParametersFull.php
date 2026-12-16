<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The list has AddFilterableParameter::MAX_NAMES names: a filterable parameter costs every listing a terms aggregation over more tokens.
 */
final class FilterableParametersFull extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/filterable-parameters-full';

    public function __construct()
    {
        parent::__construct('Lista parametrów filtrowalnych ma już 500 pozycji.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
