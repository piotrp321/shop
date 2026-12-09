<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Persistence\Doctrine;

use App\Pricing\Domain\Money\Currency;
use App\Pricing\Domain\Money\Money;
use App\Pricing\Domain\Price\GrossPrice;
use App\Pricing\Domain\Price\PriceBreakdown;
use App\Pricing\Domain\Price\PriceHistoryEntry;
use App\Pricing\Domain\Price\PriceModifiedConcurrently;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPrice;
use App\Pricing\Domain\Price\VariantPriceRepository;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Domain\Tax\VatRate;
use App\Pricing\Infrastructure\Persistence\Doctrine\Record\PriceHistoryRecord;
use App\Pricing\Infrastructure\Persistence\Doctrine\Record\VariantPriceRecord;
use App\Shared\Domain\Event\DomainEventPublisher;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineVariantPriceRepository implements VariantPriceRepository
{
    private const string COLUMNS = 'variant_id, currency, gross_amount, net_amount, vat_amount, vat_rate_bp, tax_class, version, updated_at';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DomainEventPublisher $events,
    ) {
    }

    public function find(VariantId $id): ?VariantPrice
    {
        $record = $this->entityManager->find(VariantPriceRecord::class, $id->toString());

        return null === $record ? null : $this->toDomain($record);
    }

    /**
     * One statement, `variant_id = ANY(:ids)`, straight on the connection: the rows are not entities, so nothing is
     * taken from or left in the identity map and the result is the stored state.
     */
    public function findMany(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        // A PostgreSQL array literal of validated UUIDs (hex digits and dashes only), bound as one parameter.
        $literal = '{'.implode(',', array_map(static fn (VariantId $id): string => $id->toString(), $ids)).'}';
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM pricing_variant_price WHERE variant_id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => $literal],
        );

        return array_map($this->fromRow(...), $rows);
    }

    /**
     * Straight on the connection like findMany(). Two statements rather than "IS NULL OR", so the cursor stays an
     * index condition of the primary key.
     */
    public function page(?VariantId $after, int $limit): array
    {
        $connection = $this->entityManager->getConnection();
        $rows = null === $after
            ? $connection->fetchAllAssociative(
                'SELECT '.self::COLUMNS.' FROM pricing_variant_price ORDER BY variant_id LIMIT :limit',
                ['limit' => $limit],
                ['limit' => ParameterType::INTEGER],
            )
            : $connection->fetchAllAssociative(
                'SELECT '.self::COLUMNS.' FROM pricing_variant_price WHERE variant_id > CAST(:after AS uuid) ORDER BY variant_id LIMIT :limit',
                ['after' => $after->toString(), 'limit' => $limit],
                ['limit' => ParameterType::INTEGER],
            );

        return array_map($this->fromRow(...), $rows);
    }

    /**
     * The price was read at version() − 1 when it has unsaved history (0 for a new one). The versioned UPDATE checks
     * that version and the primary key refuses a second first price, both inside the transaction that appends
     * the history entries. The VariantPriceChanged of the write goes to the outbox in the same transaction, after
     * the row is written: this is the one place every path of a price change passes (command.bus handlers, the demo
     * seed, the repricing after a change of the tax class), and a refused or rolled back write leaves no event. Any failure
     * rolls the transaction back and closes the entity manager; the services resetter (kernel.reset) gives the next
     * request or message a new one.
     */
    public function save(VariantPrice $price): void
    {
        $entries = $price->releaseHistory();
        $events = $price->releaseEvents();
        if ([] === $entries) {
            return;
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($price, $entries, $events): void {
                $this->write($price, $price->version() - 1, $entries);
                $this->events->publish(...$events);
            });
        } catch (OptimisticLockException) {
            throw new PriceModifiedConcurrently();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), VariantPriceRecord::PRIMARY_KEY_CONSTRAINT)) {
                throw new PriceModifiedConcurrently();
            }

            throw $e;
        }
    }

    /**
     * @param list<PriceHistoryEntry> $entries
     */
    private function write(VariantPrice $price, int $readVersion, array $entries): void
    {
        $id = $price->id()->toString();
        $record = $this->entityManager->find(VariantPriceRecord::class, $id);
        if (0 === $readVersion) {
            if (null !== $record) {
                throw new PriceModifiedConcurrently();
            }
            $record = new VariantPriceRecord($id);
            $this->entityManager->persist($record);
        } elseif (null === $record) {
            throw new PriceModifiedConcurrently();
        } else {
            // The versioned UPDATE compares with this value, so a record cached in the identity map with a newer
            // version cannot make a stale write pass.
            $record->version = $readVersion;
        }

        $breakdown = $price->breakdown();
        $record->currency = $breakdown->currency()->value;
        $record->grossAmount = $breakdown->gross()->amount();
        $record->netAmount = $breakdown->net()->amount();
        $record->vatAmount = $breakdown->vat()->amount();
        $record->vatRateBp = $breakdown->rate()->basisPoints();
        $record->taxClass = $price->taxClass()->toString();
        $record->updatedAt = $price->updatedAt();

        foreach ($entries as $entry) {
            $this->entityManager->persist($this->historyRecord($entry));
        }
        $this->entityManager->flush();

        // Doctrine sets the version it wrote. A change always moves updated_at, so the row is always written; the
        // check keeps "no history entry without a new version" even if it were not.
        if ($record->version !== $price->version()) {
            throw new \LogicException('The price row was not written with the version of the price.');
        }
    }

    private function historyRecord(PriceHistoryEntry $entry): PriceHistoryRecord
    {
        $breakdown = $entry->breakdown();

        return new PriceHistoryRecord(
            // Time-ordered, so entries of the same second keep their order.
            Uuid::v7()->toRfc4122(),
            $entry->variantId()->toString(),
            $breakdown->currency()->value,
            $breakdown->gross()->amount(),
            $breakdown->net()->amount(),
            $breakdown->vat()->amount(),
            $breakdown->rate()->basisPoints(),
            $entry->taxClass()->toString(),
            $entry->changedAt(),
            $entry->origin()->source()->value,
            $entry->origin()->actorId(),
            $entry->origin()->actorName(),
        );
    }

    /**
     * @param array<string, mixed> $row the columns of self::COLUMNS
     */
    private function fromRow(array $row): VariantPrice
    {
        \assert(\is_string($row['variant_id']) && \is_string($row['currency']) && \is_string($row['tax_class']) && \is_string($row['updated_at']));
        \assert(\is_int($row['gross_amount']) && \is_int($row['net_amount']) && \is_int($row['vat_amount']) && \is_int($row['vat_rate_bp']) && \is_int($row['version']));

        return VariantPrice::reconstitute(
            VariantId::fromString($row['variant_id']),
            PriceBreakdown::restore(
                GrossPrice::of(Money::of($row['gross_amount'], Currency::from($row['currency']))),
                $row['net_amount'],
                $row['vat_amount'],
                VatRate::fromBasisPoints($row['vat_rate_bp']),
            ),
            TaxClass::fromString($row['tax_class']),
            $row['version'],
            new \DateTimeImmutable($row['updated_at']),
        );
    }

    private function toDomain(VariantPriceRecord $record): VariantPrice
    {
        return VariantPrice::reconstitute(
            VariantId::fromString($record->variantId),
            PriceBreakdown::restore(
                GrossPrice::of(Money::of($record->grossAmount, Currency::from($record->currency))),
                $record->netAmount,
                $record->vatAmount,
                VatRate::fromBasisPoints($record->vatRateBp),
            ),
            TaxClass::fromString($record->taxClass),
            $record->version,
            $record->updatedAt,
        );
    }
}
