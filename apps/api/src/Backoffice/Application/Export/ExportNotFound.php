<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

use App\Shared\Domain\Exception\NotFound;

/**
 * An unknown job, or one the staff member may not see (U3: the same answer, the job's existence is not disclosed).
 */
final class ExportNotFound extends \RuntimeException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego eksportu.');
    }
}
