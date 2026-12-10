<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * A correction would leave less on the shelf than active reservations hold. The message, shown to the staff member
 * as it is, names the reserved quantity: a number of the stock, not of the request.
 */
final class CorrectionBelowReserved extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/correction-below-reserved';

    public function __construct(public readonly int $reserved)
    {
        parent::__construct(\sprintf('Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (%d szt.).', $reserved));
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
