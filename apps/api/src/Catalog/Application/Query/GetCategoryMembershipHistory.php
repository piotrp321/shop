<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

/**
 * The categories of products and the parents of categories now and their changes since a moment
 * (docs/features/promotions/spec.md, R7): what Pricing needs to tell whether a promotion of a category covered a
 * product at a past moment.
 */
final readonly class GetCategoryMembershipHistory
{
    /**
     * @param list<string> $productIds validated UUIDs
     */
    public function __construct(
        public array $productIds,
        public \DateTimeImmutable $since,
    ) {
    }
}
