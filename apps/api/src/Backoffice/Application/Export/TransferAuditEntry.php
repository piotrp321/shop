<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Export;

/**
 * An issue of a download address of a job's file (S5): who, when and from which address.
 */
final readonly class TransferAuditEntry
{
    public function __construct(
        public string $transferId,
        public string $file,
        public string $staffId,
        public string $staffName,
        public \DateTimeImmutable $at,
        public ?string $clientIp,
    ) {
    }
}
