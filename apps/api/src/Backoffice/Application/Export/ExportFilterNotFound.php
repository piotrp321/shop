<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\NotFound;

/**
 * A filter of an export names something that does not exist (e.g. a category): the grid's Polish message.
 */
final class ExportFilterNotFound extends \RuntimeException implements NotFound
{
}
