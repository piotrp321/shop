<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * A unit the import does not apply: its errors go to the report and the next unit follows (I4). A retryable one (a
 * concurrent change of the same record) is applied once more after a new read, and then is an error (I10).
 */
final class ImportUnitRejected extends \RuntimeException
{
    /**
     * @param non-empty-list<ImportRowError> $errors
     */
    public function __construct(public readonly array $errors, public readonly bool $retryable = false, ?\Throwable $previous = null)
    {
        parent::__construct('The unit of the import was rejected.', 0, $previous);
    }
}
