<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Export;

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * The snapshot of an export is gone (an expired point in time, an index deleted by a rebuild): the job fails at once with
 * the message of E5, without retries.
 */
final class ExportSnapshotLost extends \RuntimeException implements UnrecoverableExceptionInterface
{
    public const string POLISH = 'Eksport przerwany: migawka indeksu wygasła albo indeks został przebudowany. Uruchom eksport ponownie.';
}
