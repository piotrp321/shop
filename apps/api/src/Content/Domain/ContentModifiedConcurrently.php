<?php

declare(strict_types=1);

namespace App\Content\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The content is not at the version the change is based on.
 */
final class ContentModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Treść została w międzyczasie zmieniona. Odśwież ją i spróbuj ponownie.');
    }
}
