<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Csv;

/**
 * The file is not a CSV of the panel's format; the message is Polish and names the row or the column at fault.
 */
final class InvalidCsvFile extends \RuntimeException
{
}
