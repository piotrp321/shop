<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * A correction based on a version of the stock other than the stored one: the staff member saw a stale stock.
 */
final class StockModifiedConcurrently extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/stock-modified';

    public function __construct()
    {
        parent::__construct('Stan został w międzyczasie zmieniony. Odśwież go i spróbuj ponownie.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
