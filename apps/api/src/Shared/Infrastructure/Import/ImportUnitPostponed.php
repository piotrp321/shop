<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * A unit the module cannot apply for now (the search index is rebuilt): the batch comes back later from this unit,
 * without an error and without progress for it (I11).
 */
final class ImportUnitPostponed extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The unit of the import was postponed.', 0, $previous);
    }
}
