<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Events;

use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceChangeOrigin;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Price\VariantPriceChanged;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineVariantPriceRepository;
use App\Tests\Integration\Shared\Messaging\MessagingKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * VariantPriceChanged goes to the outbox (the real Doctrine transport of the `test_messaging` kernel) in the
 * transaction of the price write: a committed save leaves one event, a rolled back or refused one leaves none.
 */
final class PriceChangeOutboxTest extends MessagingKernelTestCase
{
    use Factories;

    private EntityManagerInterface $entityManager;
    private DoctrineVariantPriceRepository $prices;

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->prices = new DoctrineVariantPriceRepository($entityManager, $this->publisher());
        // Every test starts without prices.
        $this->connection()->executeStatement('DELETE FROM pricing_price_history');
        $this->connection()->executeStatement('DELETE FROM pricing_variant_price');
    }

    public function testASavedPriceLeavesOneEventWithItsSourceInTheOutbox(): void
    {
        $price = $this->newPrice(PriceChangeOrigin::staff('sub-1', 'Anna Admin'));

        $this->prices->save($price);

        self::assertSame([[$price->id()->toString(), PriceChangeSource::Staff]], $this->outboxEvents());
    }

    public function testEveryChangeSavedIsOneEvent(): void
    {
        $price = $this->newPrice(PriceChangeOrigin::seed(), new \DateTimeImmutable('-1 hour'));
        $this->prices->save($price);
        $price->changeGross(GrossPrice::pln(7777), new PolishVatRates(), PriceChangeOrigin::staff('sub-1', 'Anna Admin'), new \DateTimeImmutable('-30 minutes'));
        $price->changeGross(GrossPrice::pln(8888), new PolishVatRates(), PriceChangeOrigin::staff('sub-1', 'Anna Admin'), new \DateTimeImmutable('-29 minutes'));
        $this->prices->save($price);
        // Unchanged: nothing is written, nothing published.
        $this->prices->save($price);

        $id = $price->id()->toString();
        self::assertSame([[$id, PriceChangeSource::Seed], [$id, PriceChangeSource::Staff]], $this->outboxEvents());
    }

    public function testARolledBackWriteTransactionLeavesNoEvent(): void
    {
        $price = $this->newPrice(PriceChangeOrigin::seed());

        $failure = null;
        try {
            $this->entityManager->wrapInTransaction(function () use ($price): void {
                $this->prices->save($price);
                self::assertSame(1, $this->rows('outbox'), 'the event is written in the transaction');

                throw new \LogicException('Failure before commit.');
            });
        } catch (\LogicException $e) {
            $failure = $e;
        }

        self::assertSame('Failure before commit.', $failure->getMessage());
        self::assertSame(0, $this->rows('outbox'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM pricing_variant_price WHERE variant_id = ?', [$price->id()->toString()]));
    }

    private function newPrice(PriceChangeOrigin $origin, ?\DateTimeImmutable $at = null): VariantPrice
    {
        return VariantPrice::create(VariantId::fromString((string) Uuid::v7()), GrossPrice::pln(5490), TaxClass::fromString('standard'), new PolishVatRates(), $origin, $at);
    }

    /**
     * @return list<array{string, PriceChangeSource}> the events in the outbox, oldest change first
     */
    private function outboxEvents(): array
    {
        $events = [];
        // Read until the transport has no message left. It hands them out by `available_at`, which is stored to the
        // second, so two saves within one second come out in no set order: sort by the moment of the change instead.
        while ([] !== $envelopes = [...$this->transport('outbox')->get()]) {
            foreach ($envelopes as $envelope) {
                $event = $envelope->getMessage();
                self::assertInstanceOf(VariantPriceChanged::class, $event);
                $events[] = $event;
            }
        }
        usort($events, static fn (VariantPriceChanged $a, VariantPriceChanged $b): int => $a->occurredAt <=> $b->occurredAt);

        return array_map(static fn (VariantPriceChanged $event): array => [$event->variantId, $event->source], $events);
    }
}
