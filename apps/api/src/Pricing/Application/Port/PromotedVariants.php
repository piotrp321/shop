<?php

declare(strict_types=1);

namespace App\Pricing\Application\Port;

/**
 * The variants in the promotions active at a moment, the newest promotion first, for a section of the home page.
 */
interface PromotedVariants
{
    /**
     * @param positive-int $limit the most variants to read
     *
     * @return list<string> variant ids (lower case), distinct, by the start of their promotion (latest first), then by the id of the promotion and of the variant
     */
    public function at(\DateTimeImmutable $moment, int $limit): array;
}
