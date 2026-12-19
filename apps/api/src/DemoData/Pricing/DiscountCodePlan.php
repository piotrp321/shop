<?php

declare(strict_types=1);

namespace App\DemoData\Pricing;

use App\DemoData\Identity\DemoUuid;
use App\DemoData\Random\Prng;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\DiscountCode\DiscountCodeValue;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Domain\DiscountCode\DiscountValue;
use App\Pricing\Domain\DiscountCode\MinimumOrder;
use App\Pricing\Domain\DiscountCode\UsageLimit;
use App\Pricing\Domain\DiscountCode\ValidityPeriod;

/**
 * The historical discount codes of the generated orders (spec: "Realizm", "Zamówienia"): a dozen and a half codes
 * named after the season or the campaign of the month they start in and its year (`ZIMA-24`), one after another over the three years before the anchor,
 * each valid for two to six weeks and ended, but the last one, which runs two to four weeks past the anchor (P8: a code
 * needs no message at its end, so the shop has a code of its own to use right after the generation). Every third code takes an amount off with a minimum
 * five times higher, the others a percent; every fourth has a usage limit. Combination flags vary (decision R5): every
 * fifth code combines with a cart promotion, every seventh does not combine with a catalog promotion, every sixth does
 * not combine with the free delivery; the others have the defaults. The ids are UUID v5 `code:<n>` from 1. The
 * codes of the seed (`fixtures/discount-codes.yaml`) are not touched: no text here is theirs. A pure function of the
 * seed and the anchor.
 */
final class DiscountCodePlan
{
    public const string STREAM = 'code';
    private const int HISTORY_DAYS = 1_095;
    private const int DAY_SECONDS = 86_400;
    private const int CREATED_BEFORE_DAYS = 7;
    /** Every code but the last ends this long before the anchor at the latest. */
    private const int ENDED_BEFORE_DAYS = 2;
    /** The last code ends this many days after the anchor. */
    private const array ACTIVE_AFTER_DAYS = [14, 28];
    private const int COUNT = 14;
    /** The limits of every fourth code; the first is low, so a busy history uses it up. */
    private const array LIMITS = [150, 500, 1_000, 2_000];
    /** The name of a code by the month it starts in (1 to 12): the campaign fits the season of its period. */
    private const array NAMES_BY_MONTH = [1 => 'NOWYROK', 2 => 'WALENTYNKI', 3 => 'WIOSNA', 4 => 'WIELKANOC', 5 => 'MAJOWKA', 6 => 'LATO', 7 => 'WAKACJE', 8 => 'KONIECLATA', 9 => 'SZKOLA', 10 => 'JESIEN', 11 => 'BLACKWEEK', 12 => 'ZIMA'];
    private const array PERCENTS = [5, 10, 15, 20];
    private const array AMOUNTS_ZLOTYS = [20, 30, 50, 100];

    public function __construct(
        private readonly string $namespace,
        private readonly \DateTimeImmutable $anchor,
    ) {
    }

    /**
     * @return list<DiscountCodeSpec> in the order of their start
     */
    public function codes(): array
    {
        $today = intdiv($this->anchor->getTimestamp(), self::DAY_SECONDS) * self::DAY_SECONDS;
        $slotDays = intdiv(self::HISTORY_DAYS, self::COUNT);

        $codes = [];
        $used = [];
        for ($index = 0; $index < self::COUNT; ++$index) {
            $prng = Prng::forPart($this->namespace, self::STREAM, $index);
            $days = $prng->int(14, 42);
            // The slot of the code: a code starts in the first two thirds of its slot and ends with the slot at the latest.
            $slotStart = $today - (self::HISTORY_DAYS - $index * $slotDays) * self::DAY_SECONDS;
            $startsAt = $slotStart + $prng->int(0, intdiv($slotDays * 2, 3)) * self::DAY_SECONDS;
            $endsAt = self::COUNT - 1 === $index
                ? $today + $prng->int(...self::ACTIVE_AFTER_DAYS) * self::DAY_SECONDS
                : min($startsAt + $days * self::DAY_SECONDS, $today - self::ENDED_BEFORE_DAYS * self::DAY_SECONDS);
            $period = ValidityPeriod::of(new \DateTimeImmutable('@'.$startsAt), new \DateTimeImmutable('@'.$endsAt));

            // Two codes may start in one month of one year: the later one is told apart by a letter.
            $text = self::NAMES_BY_MONTH[(int) $period->startsAt()->format('n')].'-'.$period->startsAt()->format('y');
            while (isset($used[$text])) {
                $text .= 'B';
            }
            $used[$text] = true;

            $amount = 2 === $index % 3;
            $value = $amount
                ? DiscountValue::of(DiscountKind::Amount, $prng->pick(self::AMOUNTS_ZLOTYS) * 100)
                : DiscountValue::of(DiscountKind::Percent, $prng->pick(self::PERCENTS));
            $minimum = $amount ? MinimumOrder::of($value->value() * 5) : null;

            $codes[] = new DiscountCodeSpec(
                DemoUuid::v5($this->namespace, 'code:'.($index + 1)),
                DiscountCodeValue::of($text),
                $value,
                $minimum,
                $period,
                0 === $index % 4 ? UsageLimit::of(self::LIMITS[intdiv($index, 4)]) : null,
                true,
                $period->startsAt()->modify(\sprintf('-%d days', self::CREATED_BEFORE_DAYS)),
                Combinations::of(DiscountType::Code, 3 !== $index % 7, 1 === $index % 5, false, 4 !== $index % 6),
            );
        }

        return $codes;
    }
}
