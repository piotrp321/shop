<?php

declare(strict_types=1);

namespace App\Pricing\Application\Command;

use App\Pricing\Application\Audit\PricingAudit;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Application\Port\Clock;
use App\Pricing\Application\Port\PromotionBoundaries;
use App\Pricing\Application\Port\PromotionWriteLock;
use App\Pricing\Domain\Promotion\InvalidPromotion;
use App\Pricing\Domain\Promotion\PromotionModifiedConcurrently;
use App\Pricing\Domain\Promotion\PromotionNotEditable;
use App\Pricing\Domain\Promotion\PromotionNotFound;
use App\Pricing\Domain\Promotion\PromotionRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Changes a promotion in the transaction of command.bus, under the exclusive lock of the promotion writes: the version
 * first, then the rules of the promotion for its status at now (read after the lock), the variants it gains (they must
 * exist and have a current price; the ones it keeps are not asked) and a new category (it must exist). Then the
 * boundaries of the new period are scheduled.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class RevisePromotionHandler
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
     * @throws PromotionNotFound
     * @throws PromotionModifiedConcurrently
     * @throws PromotionNotEditable
     * @throws InvalidPromotion
     * @throws InvalidPromotionVariants
     */
    public function __invoke(RevisePromotion $command): void
    {
        $this->lock->exclusive();
        $now = $this->clock->now();

        $promotion = PromotionWrites::load($this->promotions, $command->id, $command->expectedVersion);
        [$type, $benefit, $variantIds, $categoryId, $minimum, $combinations] = PromotionWrites::terms($command->terms);
        $before = PricingAudit::promotionValues($promotion);
        $added = $promotion->newVariantsAmong($variantIds);
        $previousPeriod = $promotion->period();
        $previousCategory = $promotion->categoryId();
        $categoryChanged = null !== $categoryId && (null === $previousCategory || !$categoryId->equals($previousCategory));
        $promotion->revise(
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
        $this->variantRules->assertCanJoin($added);
        if ($categoryChanged) {
            PromotionWrites::assertCategoryExists($this->categories, $categoryId);
        }

        $this->promotions->save($promotion);
        $this->boundaries->promotionSaved($promotion, $previousPeriod, $now, true);

        $after = PricingAudit::promotionValues($promotion);
        if ($before === $after) {
            $this->audit->noChange();

            return;
        }
        $this->audit->record(AuditChange::updated(PricingAudit::promotion(), $command->id, $promotion->name(), $before, $after));
    }
}
