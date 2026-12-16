<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Application;

use App\Pricing\Application\Command\CreateDiscountCode;
use App\Pricing\Application\Command\CreateDiscountCodeHandler;
use App\Pricing\Application\Command\ReviseDiscountCode;
use App\Pricing\Application\Command\ReviseDiscountCodeHandler;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\DiscountCode\DiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountCodeId;
use App\Pricing\Domain\DiscountCode\DiscountCodeUsage;
use App\Pricing\Domain\DiscountCode\DiscountCodeUsageId;
use App\Pricing\Domain\DiscountCode\DiscountCodeValue;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Domain\DiscountCode\DiscountValue;
use App\Pricing\Domain\DiscountCode\InvalidDiscountCode;
use App\Pricing\Domain\DiscountCode\OrderId;
use App\Pricing\Domain\DiscountCode\UsageLimit;
use App\Pricing\Domain\DiscountCode\ValidityPeriod;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Pricing\FixedPricingClock;
use App\Tests\Unit\Pricing\InMemoryDiscountCodeRepository;
use App\Tests\Unit\Pricing\InMemoryDiscountCodeUsages;
use App\Tests\Unit\Pricing\PricingJournal;
use PHPUnit\Framework\TestCase;

/**
 * CreateDiscountCode and ReviseDiscountCode with in-memory adapters.
 */
final class DiscountCodeCommandsTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6c00';
    private const string NOW = '2026-11-10T12:00:00.400000Z';

    private PricingJournal $journal;
    private InMemoryDiscountCodeRepository $codes;
    private InMemoryDiscountCodeUsages $usages;
    private FixedPricingClock $clock;
    private CreateDiscountCodeHandler $create;
    private ReviseDiscountCodeHandler $revise;
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->audit = new RecordingAuditTrail();
        $this->journal = new PricingJournal();
        $this->codes = new InMemoryDiscountCodeRepository($this->journal);
        $this->usages = new InMemoryDiscountCodeUsages($this->journal);
        $this->clock = new FixedPricingClock(self::NOW, $this->journal);
        $this->create = new CreateDiscountCodeHandler($this->codes, $this->clock, $this->audit);
        $this->revise = new ReviseDiscountCodeHandler($this->codes, $this->usages, $this->clock, $this->audit);
    }

    public function testCreateStoresTheCodeOfTheStaffMember(): void
    {
        ($this->create)(self::creation(code: ' minus50 ', kind: DiscountKind::Amount, value: 5000, minimum: 30000, limit: 100));

        $code = $this->codes->find(DiscountCodeId::fromString(self::ID));
        self::assertNotNull($code);
        self::assertSame('MINUS50', $code->code()->toString());
        self::assertTrue($code->value()->equals(DiscountValue::of(DiscountKind::Amount, 5000)));
        self::assertSame(30000, $code->minimumOrder()?->gross());
        self::assertSame(100, $code->usageLimit()?->value());
        self::assertSame('2026-11-01T00:00:00+00:00', $code->period()->startsAt()->format(\DATE_ATOM));
        self::assertNull($code->period()->endsAt());
        self::assertTrue($code->isEnabled());
        self::assertSame(['sub-1', 'Ola'], [$code->createdBy()?->id(), $code->createdBy()?->name()]);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $code->createdAt());
    }

    public function testCreateAndReviseLeaveEntriesWithTheValueBeforeAndAfter(): void
    {
        ($this->create)(self::creation(value: 90, startsAt: '2026-12-01T00:00:00Z'));
        ($this->revise)($this->revision(value: 5, startsAt: '2026-12-01T00:00:00Z'));
        ($this->revise)($this->revision(expectedVersion: 2, value: 5, startsAt: '2026-12-01T00:00:00Z'));

        [$created, $updated] = $this->audit->changes;
        self::assertSame(['discount_code', 'created', 'WITAJ10', 90], [$created->resource->type, $created->action, $created->resourceLabel, $created->writtenAfter()['value'] ?? null]);
        self::assertSame(['updated', ['value' => 90], ['value' => 5]], [$updated->action, $updated->writtenBefore(), $updated->writtenAfter()]);
        self::assertSame(1, $this->audit->noChanges);
    }

    public function testCreateWithoutAnActorIsTheSystem(): void
    {
        ($this->create)(new CreateDiscountCode(self::ID, 'WITAJ10', DiscountKind::Percent, 10, null, new \DateTimeImmutable(self::NOW), null, null, true, true, true, true, null, null));

        self::assertNull($this->codes->find(DiscountCodeId::fromString(self::ID))?->createdBy());
    }

    public function testReviseLocksTheCodeThenReadsTheClockAndTheUsesThenSaves(): void
    {
        $this->codes->store($this->stored(self::ID, 'WITAJ10', '2026-11-01T00:00:00Z', null, 10));
        $this->use(3);

        ($this->revise)($this->revision(limit: 5, enabled: false));

        self::assertSame(['lock', 'clock', 'active uses', 'save'], $this->journal->entries);
        $code = $this->codes->find(DiscountCodeId::fromString(self::ID));
        self::assertNotNull($code);
        self::assertSame(5, $code->usageLimit()?->value());
        self::assertFalse($code->isEnabled());
        self::assertSame(2, $code->version());
        self::assertSame(['sub-2', 'Bartek'], [$code->updatedBy()?->id(), $code->updatedBy()?->name()]);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $code->updatedAt());
    }

    public function testReviseRefusesAnInvalidValueBeforeTheVersion(): void
    {
        $this->codes->store($this->stored(self::ID, 'WITAJ10', '2026-11-01T00:00:00Z', null, null));

        $this->expectExceptionObject(InvalidDiscountCode::percent());
        ($this->revise)($this->revision(expectedVersion: 2, value: 0));
    }

    private function use(int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->usages->add(DiscountCodeUsage::record(
                DiscountCodeUsageId::fromString(\sprintf('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6d%02d', $i)),
                DiscountCodeId::fromString(self::ID),
                OrderId::fromString(\sprintf('0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c6e%02d', $i)),
                new \DateTimeImmutable('2026-11-05T00:00:00Z'),
            ));
        }
    }

    private function stored(string $id, string $code, string $startsAt, ?string $endsAt, ?int $limit): DiscountCode
    {
        return DiscountCode::create(
            DiscountCodeId::fromString($id),
            DiscountCodeValue::of($code),
            DiscountValue::of(DiscountKind::Percent, 10),
            null,
            ValidityPeriod::of(new \DateTimeImmutable($startsAt), null === $endsAt ? null : new \DateTimeImmutable($endsAt)),
            null === $limit ? null : UsageLimit::of($limit),
            true,
            Combinations::defaultsFor(DiscountType::Code),
            null,
            new \DateTimeImmutable('2026-10-01T00:00:00Z'),
        );
    }

    private static function creation(
        string $code = 'WITAJ10',
        DiscountKind $kind = DiscountKind::Percent,
        int $value = 10,
        ?int $minimum = null,
        string $startsAt = '2026-11-01T00:00:00Z',
        ?string $endsAt = null,
        ?int $limit = null,
    ): CreateDiscountCode {
        return new CreateDiscountCode(self::ID, $code, $kind, $value, $minimum, new \DateTimeImmutable($startsAt), null === $endsAt ? null : new \DateTimeImmutable($endsAt), $limit, true, true, false, true, 'sub-1', 'Ola');
    }

    private function revision(
        string $id = self::ID,
        int $expectedVersion = 1,
        DiscountKind $kind = DiscountKind::Percent,
        int $value = 10,
        ?int $minimum = null,
        string $startsAt = '2026-11-01T00:00:00Z',
        ?string $endsAt = null,
        ?int $limit = null,
        bool $enabled = true,
    ): ReviseDiscountCode {
        return new ReviseDiscountCode($id, $expectedVersion, $kind, $value, $minimum, new \DateTimeImmutable($startsAt), null === $endsAt ? null : new \DateTimeImmutable($endsAt), $limit, $enabled, true, false, true, 'sub-2', 'Bartek');
    }
}
