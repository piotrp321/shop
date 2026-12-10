<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering\Application;

use App\Ordering\Application\PersonalDataRetention;
use App\Ordering\Application\Port\OrderPersonalData;
use App\Tests\Unit\Ordering\FixedOrderingClock;
use PHPUnit\Framework\TestCase;

/**
 * The walk of the retention of personal data (docs/features/privacy/spec.md, P1): the boundary is 30 days before the
 * start, the same for every batch, and the walk goes on while the batches are full.
 */
final class PersonalDataRetentionTest extends TestCase
{
    public function testItAnonymizesBatchesPlacedMoreThanThirtyDaysBeforeTheStartUntilABatchIsNotFull(): void
    {
        $clock = new FixedOrderingClock(new \DateTimeImmutable('2026-12-06 14:00:00+00:00'));
        $orders = new class($clock) implements OrderPersonalData {
            /** @var list<array{string, int}> */
            public array $calls = [];
            private int $left = 7;

            public function __construct(private readonly FixedOrderingClock $clock)
            {
            }

            public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int
            {
                $this->calls[] = [$placedBefore->format(\DATE_ATOM), $limit];
                // The clock goes on while the batches run; the boundary must not follow it.
                $this->clock->now = $this->clock->now->modify('+1 hour');
                $taken = min($limit, $this->left);
                $this->left -= $taken;

                return $taken;
            }

            public function clearRequestDescriptionsSubmittedBefore(\DateTimeImmutable $submittedBefore, int $limit): int
            {
                return 0;
            }

            public function clearRequestDescriptionsSubmittedBefore(\DateTimeImmutable $submittedBefore, int $limit): int
            {
                return 0;
            }
        };

        $anonymized = new PersonalDataRetention($orders, $clock)->anonymizeExpired(3);

        self::assertSame(7, $anonymized);
        self::assertSame(array_fill(0, 3, ['2026-11-06T14:00:00+00:00', 3]), $orders->calls);
    }

    public function testAnEmptyFirstBatchEndsTheWalk(): void
    {
        $orders = new class implements OrderPersonalData {
            public int $calls = 0;

            public function anonymizePlacedBefore(\DateTimeImmutable $placedBefore, int $limit): int
            {
                ++$this->calls;

                return 0;
            }

            public function clearRequestDescriptionsSubmittedBefore(\DateTimeImmutable $submittedBefore, int $limit): int
            {
                return 0;
            }
        };

        self::assertSame(0, new PersonalDataRetention($orders, new FixedOrderingClock(new \DateTimeImmutable('2026-12-06 14:00:00+00:00')))->anonymizeExpired(100));
        self::assertSame(1, $orders->calls);
    }
}
