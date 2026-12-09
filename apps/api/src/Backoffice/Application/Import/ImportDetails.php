<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Import;

use App\Backoffice\Application\Export\TransferAuditEntry;

final readonly class ImportDetails
{
    /**
     * @param list<TransferAuditEntry> $audit
     */
    public function __construct(
        public ImportJob $job,
        public array $audit,
    ) {
    }
}
