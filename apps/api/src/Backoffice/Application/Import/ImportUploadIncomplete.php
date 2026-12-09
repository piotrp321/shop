<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * Garage refused the list of parts: a part is missing or was sent again after the list was made.
 */
final class ImportUploadIncomplete extends \RuntimeException implements InvalidInput
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Nie wszystkie części pliku dotarły. Wyślij plik jeszcze raz.', 0, $previous);
    }
}
