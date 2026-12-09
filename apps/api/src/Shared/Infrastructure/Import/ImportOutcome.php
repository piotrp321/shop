<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * What a valid unit does to the data (I3): creates a record, changes one, or leaves it as it is.
 */
enum ImportOutcome: string
{
    case Created = 'created';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
}
