<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * Removes a finished job with its file and audit (R3); the caller has checked the access (U3).
 */
final readonly class DeleteExport
{
    public function __construct(public string $id)
    {
    }
}
