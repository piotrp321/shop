<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * Cancels a pending or running job (E9); the caller has checked the access (U3).
 */
final readonly class CancelExport
{
    public function __construct(public string $id)
    {
    }
}
