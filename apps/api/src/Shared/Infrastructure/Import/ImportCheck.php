<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

/**
 * The result of the check of one unit: either its errors or what it would do.
 */
final readonly class ImportCheck
{
    /**
     * @param list<ImportRowError> $errors
     */
    private function __construct(
        public array $errors,
        public ?ImportOutcome $outcome,
    ) {
    }

    public static function valid(ImportOutcome $outcome): self
    {
        return new self([], $outcome);
    }

    /**
     * @param non-empty-list<ImportRowError> $errors
     */
    public static function invalid(array $errors): self
    {
        return new self($errors, null);
    }
}
