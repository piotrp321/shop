<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * A customer may not submit the request now (ReturnRequestWindow): the order is not delivered, or the time of the kind
 * is over.
 */
final class ReturnRequestWindowClosed extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/return-request-window-closed';

    public static function notDelivered(): self
    {
        return new self('Zgłoszenie można złożyć dopiero po dostarczeniu zamówienia.');
    }

    public static function over(ReturnRequestKind $kind): self
    {
        return new self(ReturnRequestKind::Withdrawal === $kind
            ? 'Minęło 14 dni od dostarczenia zamówienia: zwrotu nie można już zgłosić. Możesz zgłosić reklamację.'
            : 'Minęły 24 miesiące od dostarczenia zamówienia: reklamacji nie można już zgłosić.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
