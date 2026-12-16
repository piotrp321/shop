<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Application\Audit\PricingAudit;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\PromotionBoundaries;
use App\Pricing\Application\Port\PromotionWriteLock;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionPriceChangeSource;
use App\Pricing\Domain\Promotion\PromotionRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Plans a promotion in the transaction of command.bus, under the exclusive lock of the promotion writes: the clock is
 * read after the lock, the promotion checks its own rules, its variants must exist and have a current price and its
 * category must exist (promotions may overlap, R2). Then the boundaries of its period are scheduled; the start of a
 * seeded promotion is not (the seed needs no event for it).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class PlanPromotionHandler
{
    public function __construct(
        private PromotionRepository $promotions,
        private PromotionVariantRules $variantRules,
        private PromotionWriteLock $lock,
        private Clock $clock,
        private PromotionBoundaries $boundaries,
        private CatalogCategories $categories,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws InvalidPromotion
     * @throws InvalidPromotionVariants
     */
    public function __invoke(PlanPromotion $command): void
    {
        $this->lock->exclusive();
        $now = $this->clock->now();

        [$type, $benefit, $variantIds, $categoryId, $minimum, $combinations] = PromotionWrites::terms($command->terms);
        $promotion = Promotion::plan(
            PromotionId::fromString($command->id),
            $type,
            $command->name,
            $benefit,
            $command->startsAt,
            $command->endsAt,
            $variantIds,
            $categoryId,
            $minimum,
            $combinations,
            PromotionWrites::actor($command->actorId, $command->actorName),
            $now,
        );
        $this->variantRules->assertCanJoin($variantIds);
        PromotionWrites::assertCategoryExists($this->categories, $categoryId);

        $this->promotions->save($promotion);
        $this->boundaries->promotionSaved($promotion, null, $now, PromotionPriceChangeSource::Seed !== $command->source || $promotion->period()->startsAt() > Promotion::startOfNow($now));
        // The demo seed is no operation of the staff.
        if (PromotionPriceChangeSource::Seed !== $command->source) {
            $this->audit->record(AuditChange::created(PricingAudit::promotion(), $command->id, $promotion->name(), PricingAudit::promotionValues($promotion)));
        }
    }
}
