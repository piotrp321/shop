<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Domain\DiscountCode\DiscountCodeStatus;

/**
 * A page of the export of the discount code list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the filters of
 * the list, the status taken at the start of the job, and only the codes created at or before it. Answered with a
 * {@see DiscountCodeExportPage}.
 */
final readonly class ExportDiscountCodes
{
    /**
     * @param DiscountCodeStatus|null   $status    only the codes in this status at the start of the job
     * @param string|null               $q         the beginning of the text of the code, in any case, as the rule of texts
     *                                             trimmed it (Text::normalize)
     * @param \DateTimeImmutable        $startedAt the start of the job: later codes are not exported, and the status is the
     *                                             one at this moment
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned
     * @param positive-int              $limit
     */
    public function __construct(
        public ?DiscountCodeStatus $status,
        public ?string $q,
        public \DateTimeImmutable $startedAt,
        public ?array $cursor,
        public int $limit,
    ) {
    }
}
