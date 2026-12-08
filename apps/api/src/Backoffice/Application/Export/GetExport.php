<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * One job with the audit of its downloads (the caller shows the audit to an administrator only, S5); null when unknown.
 */
final readonly class GetExport
{
    public function __construct(public string $id)
    {
    }
}
