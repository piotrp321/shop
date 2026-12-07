<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * The filters of an export break the rules of the grid: a 400 with the violations at `filters.<name>`, as the grid's
 * list answers to the same query.
 */
final class InvalidExportFilters extends \RuntimeException
{
    public function __construct(public readonly ConstraintViolationListInterface $violations)
    {
        parent::__construct('The filters of the export are invalid.');
    }
}
