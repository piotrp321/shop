<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

final readonly class ExportDetails
{
    /**
     * @param list<TransferAuditEntry> $audit
     */
    public function __construct(
        public ExportJob $job,
        public array $audit,
    ) {
    }
}
