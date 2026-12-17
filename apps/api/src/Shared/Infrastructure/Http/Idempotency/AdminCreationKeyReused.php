<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Idempotency;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * The Idempotency-Key of a creation came again with another request or for another operation: nothing is created and
 * nothing of the object of the key is told.
 */
final class AdminCreationKeyReused extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/creation-key-reused';

    public function __construct()
    {
        parent::__construct('Ten formularz został już zapisany z inną treścią. Nowy obiekt utwórz w nowym formularzu.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
