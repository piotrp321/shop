<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;

/**
 * Plans a new promotion. A start that is null or not after now starts it now (at the start of now). A staff change
 * names the staff member, a seed change has no actor. The source tells whether the start needs an event: a seed has none
 * (`make seed` purges the store afterwards), a staff write has.
 */
final readonly class PlanPromotion
{
    /**
     * @param string $id the UUID of the new promotion, chosen by the caller
     */
    private function __construct(
        public string $id,
        public string $name,
        public PromotionTerms $terms,
        public ?\DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public ?string $actorId,
        public ?string $actorName,
        public PromotionPriceChangeSource $source,
    ) {
    }

    /**
     * @param string $actorId   the `sub` of the backoffice token
     * @param string $actorName the name of the staff member from the token
     */
    public static function byStaff(string $id, string $name, PromotionTerms $terms, ?\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, string $actorId, string $actorName): self
    {
        return new self($id, $name, $terms, $startsAt, $endsAt, $actorId, $actorName, PromotionPriceChangeSource::Promotion);
    }

    /**
     * The demo data: a promotion without an actor (source `seed`) that starts now, or at the given later moment.
     */
    public static function bySeed(string $id, string $name, PromotionTerms $terms, \DateTimeImmutable $endsAt, ?\DateTimeImmutable $startsAt = null): self
    {
        return new self($id, $name, $terms, $startsAt, $endsAt, null, null, PromotionPriceChangeSource::Seed);
    }
}
