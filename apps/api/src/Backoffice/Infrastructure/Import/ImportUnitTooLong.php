<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Import;

/**
 * A record, or the rows of one product, longer than the range a batch reads: the job fails with the Polish reason.
 */
final class ImportUnitTooLong extends \RuntimeException
{
    public function __construct(int $row, int $rangeBytes)
    {
        parent::__construct(\sprintf(
            'Wiersz %d albo wiersze jednego produktu od niego zajmują więcej niż %d KB. Sprawdź, czy w pliku nie brakuje cudzysłowu zamykającego.',
            $row,
            intdiv($rangeBytes, 1024),
        ));
    }
}
