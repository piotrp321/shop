<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Export;

/**
 * An export whose jobs and files are kept shorter than the year of the others (docs/features/csv-transfer/spec.md, R2),
 * e.g. the audit trail for 7 days.
 */
interface ShortLivedExportSource
{
    /**
     * A relative date of DateTimeImmutable::modify(), e.g. `+7 days`.
     */
    public function retention(): string;
}
