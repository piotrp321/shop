<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Export;

/**
 * A filter of an export names something that does not exist (e.g. a category): 404 with the Polish message, before the job
 * is created.
 */
final class ExportFilterNotFound extends \RuntimeException
{
    public function __construct(public readonly string $polishMessage)
    {
        parent::__construct($polishMessage);
    }
}
