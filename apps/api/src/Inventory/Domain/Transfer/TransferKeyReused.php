<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Transfer;

use App\Shared\Domain\Exception\Conflict;

/**
 * The `Idempotency-Key` belongs to a transfer with other warehouses, lines or note.
 */
final class TransferKeyReused extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Ten klucz Idempotency-Key należy do innego przesunięcia.');
    }
}
