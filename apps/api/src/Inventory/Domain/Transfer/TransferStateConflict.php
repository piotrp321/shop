<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Shared\Domain\Exception\Conflict;

/**
 * A transition the transfer cannot make from its status, also one it has made already.
 */
final class TransferStateConflict extends \DomainException implements Conflict
{
    public function __construct(TransferTransition $transition)
    {
        parent::__construct(match ($transition) {
            TransferTransition::Dispatch => 'Przesunięcie można wydać tylko, gdy jest utworzone. Odśwież je.',
            TransferTransition::Receive => 'Przesunięcie można przyjąć tylko, gdy jest w drodze. Odśwież je.',
            TransferTransition::Cancel => 'Przesunięcia przyjętego albo anulowanego nie można anulować. Odśwież je.',
        });
    }
}
