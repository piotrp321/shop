<?php

declare(strict_types=1);

namespace App\Ordering\Domain;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The Idempotency-Key was used by another request of the order with another content. Carries no data of that request.
 */
final class ReturnRequestKeyReused extends \DomainException implements Conflict, TypedProblem
{
    public function __construct()
    {
        parent::__construct('Ten klucz żądania był już użyty dla innego zgłoszenia.');
    }

    public function problemType(): string
    {
        return IdempotencyKeyReused::TYPE;
    }
}
