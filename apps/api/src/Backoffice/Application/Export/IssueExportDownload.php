<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * Issues a presigned address of the file of a completed job and records it (E10, S5); the caller has checked the access
 * (U3). The handler returns the address.
 */
final readonly class IssueExportDownload
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffName,
        public ?string $clientIp,
    ) {
    }
}
