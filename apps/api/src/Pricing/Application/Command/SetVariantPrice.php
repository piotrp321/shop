<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Domain\Price\PriceChangeSource;

/**
 * Sets the gross price of a product variant. A staff change names the staff member, a seed change has no actor.
 */
final readonly class SetVariantPrice
{
    /**
     * @param int      $gross           in grosze
     * @param int|null $expectedVersion the version the change is based on; null when the variant had no price
     */
    private function __construct(
        public string $variantId,
        public int $gross,
        public ?int $expectedVersion,
        public PriceChangeSource $source,
        public ?string $actorId,
        public ?string $actorName,
        public bool $audited = true,
    ) {
    }

    /**
     * @param string $actorId   the `sub` of the backoffice token
     * @param string $actorName the name of the staff member from the token
     * @param bool   $audited   false for a row of an import: the import has its own entry and the price its history
     */
    public static function byStaff(string $variantId, int $gross, ?int $expectedVersion, string $actorId, string $actorName, bool $audited = true): self
    {
        return new self($variantId, $gross, $expectedVersion, PriceChangeSource::Staff, $actorId, $actorName, $audited);
    }

    /**
     * The demo data: a variant that has no price yet.
     */
    public static function bySeed(string $variantId, int $gross): self
    {
        return new self($variantId, $gross, null, PriceChangeSource::Seed, null, null);
    }
}
