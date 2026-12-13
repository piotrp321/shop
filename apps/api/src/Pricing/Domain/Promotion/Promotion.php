<?php

declare(strict_types=1);

namespace App\Pricing\Domain\Promotion;

use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Shared\Domain\Text;

/**
 * A planned promotion for a period (decisions Q5, R1, R4, R5). A catalog promotion lowers by a percent or an amount
 * the prices of a list of variants or of every variant of a category and its subcategories (the scope of a category is
 * read at the moment of the price, never stored as variants). A cart promotion gives an automatic discount (a percent
 * or an amount) or the free delivery to an order from its minimum value. Both say with which other kinds of discount
 * they may be used. The status is not stored, it follows from the period and the moment: planned before the start,
 * active until before the end, ended after.
 *
 * A promotion never changes its past: once started only the name and the end change, and the end never moves before
 * now; an ended promotion changes no more, and only a planned one may be deleted. So the stored promotions are a
 * reliable history of the prices that were in force (the Omnibus price, R7).
 *
 * Every moment of a promotion is a whole second. A start at or before now becomes the start of now (now cut to its
 * second + 1 s): the history of the prices keeps seconds, so a price written before a promotion "from now" is always
 * before its start. The version is the one the state will have once saved: 1 for a new promotion, one more after a
 * revise. Promotions may overlap (R2): of the catalog promotions of a variant the lowest price wins.
 */
final class Promotion
{
    public const int MAX_NAME_LENGTH = 100;
    public const int MIN_VARIANTS = 1;
    public const int MAX_VARIANTS = 1000;
    public const int MAX_MINIMUM_ORDER = 99_999_999_999;

    /**
     * @param list<VariantId> $variantIds
     */
    private function __construct(
        private readonly PromotionId $id,
        private readonly PromotionType $type,
        private string $name,
        private PromotionBenefit $benefit,
        private PromotionPeriod $period,
        private array $variantIds,
        private ?CategoryId $categoryId,
        private ?int $minimumOrderGross,
        private Combinations $combinations,
        private readonly \DateTimeImmutable $createdAt,
        private readonly ?PromotionActor $createdBy,
        private \DateTimeImmutable $updatedAt,
        private ?PromotionActor $updatedBy,
        private int $version,
    ) {
    }

    /**
     * A new promotion. A start that is null or at or before now is the start of now ("from now").
     *
     * @param list<VariantId>     $variantIds   a catalog promotion of variants; empty for a category or a cart one
     * @param PromotionActor|null $actor        null for the demo data
     * @param Combinations        $combinations taken with the kind of the promotion (the flag of its own kind is dropped)
     *
     * @throws InvalidPromotion
     */
    public static function plan(
        PromotionId $id,
        PromotionType $type,
        string $name,
        PromotionBenefit $benefit,
        ?\DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
        array $variantIds,
        ?CategoryId $categoryId,
        ?int $minimumOrderGross,
        Combinations $combinations,
        ?PromotionActor $actor,
        \DateTimeImmutable $now,
    ): self {
        $name = self::validName($name);
        self::assertTerms($type, $benefit, $variantIds, $categoryId, $minimumOrderGross);
        $period = self::plannedPeriod($startsAt, $endsAt, $now);

        return new self(
            $id, $type, $name, $benefit, $period, $variantIds, $categoryId, $minimumOrderGross,
            $combinations->withOwn(self::discountTypeOf($type, $benefit)), $now, $actor, $now, $actor, 1,
        );
    }

    /**
     * Restores a stored promotion.
     *
     * @param list<VariantId> $variantIds
     */
    public static function reconstitute(
        PromotionId $id,
        PromotionType $type,
        string $name,
        PromotionBenefit $benefit,
        PromotionPeriod $period,
        array $variantIds,
        ?CategoryId $categoryId,
        ?int $minimumOrderGross,
        Combinations $combinations,
        \DateTimeImmutable $createdAt,
        ?PromotionActor $createdBy,
        \DateTimeImmutable $updatedAt,
        ?PromotionActor $updatedBy,
        int $version,
    ): self {
        return new self(
            $id, $type, $name, $benefit, $period, $variantIds, $categoryId, $minimumOrderGross,
            $combinations, $createdAt, $createdBy, $updatedAt, $updatedBy, $version,
        );
    }

    /**
     * Now cut to its second, plus one second: the first whole second after now.
     */
    public static function startOfNow(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.($now->getTimestamp() + 1));
    }

    /**
     * The kind of discount of a promotion for the rules of combining (R5).
     */
    public static function discountTypeOf(PromotionType $type, PromotionBenefit $benefit): DiscountType
    {
        return match (true) {
            PromotionType::Catalog === $type => DiscountType::Catalog,
            BenefitKind::FreeDelivery === $benefit->kind() => DiscountType::FreeDelivery,
            default => DiscountType::Cart,
        };
    }

    /**
     * The one way to change a promotion; what may change depends on its status at now. A planned promotion changes
     * everything but its type (a start at or before now becomes the start of now). An active one changes only its name
     * and end: any other value different from the stored one is refused, and an end at or before now ends it at the
     * start of now ("end now"). An ended one changes no more.
     *
     * @param list<VariantId> $variantIds
     *
     * @return bool whether the period changed
     *
     * @throws PromotionNotEditable
     * @throws InvalidPromotion
     */
    public function revise(
        PromotionType $type,
        string $name,
        PromotionBenefit $benefit,
        ?\DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
        array $variantIds,
        ?CategoryId $categoryId,
        ?int $minimumOrderGross,
        Combinations $combinations,
        ?PromotionActor $actor,
        \DateTimeImmutable $now,
    ): bool {
        $status = $this->status($now);
        if (PromotionStatus::Ended === $status) {
            throw PromotionNotEditable::ended();
        }
        if ($type !== $this->type) {
            throw InvalidPromotion::typeChanged();
        }

        $name = self::validName($name);
        self::assertTerms($type, $benefit, $variantIds, $categoryId, $minimumOrderGross);
        $combinations = $combinations->withOwn(self::discountTypeOf($type, $benefit));
        if (PromotionStatus::Planned === $status) {
            $period = self::plannedPeriod($startsAt, $endsAt, $now);
            $this->benefit = $benefit;
            $this->variantIds = $variantIds;
            $this->categoryId = $categoryId;
            $this->minimumOrderGross = $minimumOrderGross;
            $this->combinations = $combinations;
        } else {
            $sameStart = null !== $startsAt && PromotionPeriod::wholeSecond($startsAt) == $this->period->startsAt();
            $sameTerms = $benefit->equals($this->benefit)
                && $this->hasExactly($variantIds)
                && self::sameCategory($categoryId, $this->categoryId)
                && $minimumOrderGross === $this->minimumOrderGross
                && $combinations->equals($this->combinations);
            if (!$sameStart || !$sameTerms) {
                throw PromotionNotEditable::afterStart();
            }
            $end = PromotionPeriod::wholeSecond($endsAt) <= $now ? self::startOfNow($now) : $endsAt;
            $period = PromotionPeriod::of($this->period->startsAt(), $end);
        }

        $periodChanged = !$period->equals($this->period);
        $this->name = $name;
        $this->period = $period;
        $this->updatedAt = $now;
        $this->updatedBy = $actor;
        ++$this->version;

        return $periodChanged;
    }

    /**
     * @throws PromotionNotEditable unless the promotion is planned
     */
    public function assertDeletable(\DateTimeImmutable $now): void
    {
        if (PromotionStatus::Planned !== $this->status($now)) {
            throw PromotionNotEditable::notDeletable();
        }
    }

    /**
     * @param list<VariantId> $variantIds
     *
     * @return list<VariantId> the ones that are not in the promotion, in the order given
     */
    public function newVariantsAmong(array $variantIds): array
    {
        $current = $this->variantKeys();

        return array_values(array_filter($variantIds, static fn (VariantId $id): bool => !isset($current[$id->toString()])));
    }

    public function status(\DateTimeImmutable $now): PromotionStatus
    {
        return PromotionStatus::of($this->period, $now);
    }

    public function id(): PromotionId
    {
        return $this->id;
    }

    public function type(): PromotionType
    {
        return $this->type;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function benefit(): PromotionBenefit
    {
        return $this->benefit;
    }

    public function period(): PromotionPeriod
    {
        return $this->period;
    }

    /**
     * @return list<VariantId>
     */
    public function variantIds(): array
    {
        return $this->variantIds;
    }

    public function categoryId(): ?CategoryId
    {
        return $this->categoryId;
    }

    public function minimumOrderGross(): ?int
    {
        return $this->minimumOrderGross;
    }

    public function combinations(): Combinations
    {
        return $this->combinations;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function createdBy(): ?PromotionActor
    {
        return $this->createdBy;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function updatedBy(): ?PromotionActor
    {
        return $this->updatedBy;
    }

    public function version(): int
    {
        return $this->version;
    }

    /**
     * @throws InvalidPromotion
     */
    private static function plannedPeriod(?\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, \DateTimeImmutable $now): PromotionPeriod
    {
        if (PromotionPeriod::wholeSecond($endsAt) <= $now) {
            throw InvalidPromotion::endInThePast();
        }
        if (null === $startsAt || PromotionPeriod::wholeSecond($startsAt) <= $now) {
            $startsAt = self::startOfNow($now);
        }

        return PromotionPeriod::of($startsAt, $endsAt);
    }

    /**
     * The name of a promotion by the rule of the aggregate, also for the checks that run before a write (the demo
     * seed): the name as the promotion keeps it.
     *
     * @throws InvalidPromotion
     */
    public static function validName(string $name): string
    {
        // The rule of texts (Text): a forbidden character anywhere in the name as it came, then the ends trimmed of
        // Unicode white space and invisible characters; a name without a visible character is empty. The name keeps
        // the format characters next to a visible one (the joiner of an emoji, the tags of a flag at its end).
        if (Text::hasForbiddenCharacters($name)) {
            throw InvalidPromotion::name();
        }
        $name = Text::normalize($name);
        if ('' === $name || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw InvalidPromotion::name();
        }

        return $name;
    }

    /**
     * A catalog promotion: a percent or an amount, on 1 to 1000 distinct variants or on one category, without a
     * minimum. A cart promotion: no variants and no category, a minimum of the order, above the amount of an amount
     * discount (like a code, D1: the discount stays below the value it is taken from).
     *
     * @param list<VariantId> $variantIds
     *
     * @throws InvalidPromotion
     */
    private static function assertTerms(PromotionType $type, PromotionBenefit $benefit, array $variantIds, ?CategoryId $categoryId, ?int $minimumOrderGross): void
    {
        if (PromotionType::Cart === $type) {
            if ([] !== $variantIds || null !== $categoryId) {
                throw InvalidPromotion::scopeOfCart();
            }
            if (null === $minimumOrderGross || $minimumOrderGross < 1 || $minimumOrderGross > self::MAX_MINIMUM_ORDER) {
                throw InvalidPromotion::minimumRange();
            }
            $amount = $benefit->amountOff();
            if (null !== $amount && $minimumOrderGross <= $amount) {
                throw InvalidPromotion::minimumNotAboveAmount();
            }

            return;
        }

        if (BenefitKind::FreeDelivery === $benefit->kind()) {
            throw InvalidPromotion::freeDeliveryOfCatalog();
        }
        if (null !== $minimumOrderGross) {
            throw InvalidPromotion::minimumOfCatalog();
        }
        if (null !== $categoryId) {
            if ([] !== $variantIds) {
                throw InvalidPromotion::scopeOfCatalog();
            }

            return;
        }
        $count = \count($variantIds);
        if ($count < self::MIN_VARIANTS || $count > self::MAX_VARIANTS) {
            throw InvalidPromotion::variantCount();
        }
        $unique = [];
        foreach ($variantIds as $id) {
            $unique[$id->toString()] = true;
        }
        if (\count($unique) !== $count) {
            throw InvalidPromotion::repeatedVariant();
        }
    }

    private static function sameCategory(?CategoryId $a, ?CategoryId $b): bool
    {
        return null === $a || null === $b ? $a === $b : $a->equals($b);
    }

    /**
     * @param list<VariantId> $variantIds
     */
    private function hasExactly(array $variantIds): bool
    {
        $given = [];
        foreach ($variantIds as $id) {
            $given[$id->toString()] = true;
        }

        return $given == $this->variantKeys();
    }

    /**
     * @return array<string, true>
     */
    private function variantKeys(): array
    {
        $keys = [];
        foreach ($this->variantIds as $id) {
            $keys[$id->toString()] = true;
        }

        return $keys;
    }
}
