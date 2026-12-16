<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing;

use App\Pricing\Application\Command\SetVariantPrice;
use App\Pricing\Application\Command\SetVariantPriceHandler;
use App\Pricing\Domain\Price\PriceModifiedConcurrently;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Infrastructure\Catalog\QueryBusCatalogCategories;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrineVariantPriceRepository;
use App\Pricing\Infrastructure\Persistence\Doctrine\PostgresPromotionWriteLock;
use App\Pricing\Infrastructure\SystemClock;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Support\InMemory\RecordingDomainEventPublisher;
use App\Tests\Unit\Pricing\InMemoryVariantTaxClasses;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * SetVariantPrice on PostgreSQL as two concurrent requests on their own connections (committed, deleted after the
 * test).
 */
final class SetVariantPriceTest extends KernelTestCase
{
    use IndependentEntityManagers;

    /**
     * Both requests read version 1 and pass the handler's check; the versioned UPDATE refuses the later one.
     */
    public function testConcurrentChangesOfTheSameVersionGiveOneSuccessAndAConflict(): void
    {
        $variantId = (string) Uuid::v4();
        $this->committedVariantIds[] = $variantId;
        $this->handler($this->independentManager(), $variantId)(SetVariantPrice::bySeed($variantId, 10000));
        $competing = $this->handler($this->independentManager(), $variantId);
        $underTest = $this->handler($this->independentManager(), $variantId, static function () use ($competing, $variantId): void {
            $competing(SetVariantPrice::byStaff($variantId, 12000, 1, 'sub-2', 'Jan Admin'));
        });

        try {
            $underTest(SetVariantPrice::byStaff($variantId, 11000, 1, 'sub-1', 'Anna Admin'));
            self::fail('Expected PriceModifiedConcurrently.');
        } catch (PriceModifiedConcurrently) {
        }

        $verify = $this->independentConnection();
        self::assertSame(['gross_amount' => 12000, 'version' => 2], $verify->fetchAssociative('SELECT gross_amount, version FROM pricing_variant_price WHERE variant_id = ?', [$variantId]));
        // The first price and the one successful change.
        self::assertSame([10000, 12000], $verify->fetchFirstColumn('SELECT gross_amount FROM pricing_price_history WHERE variant_id = ? ORDER BY changed_at, id', [$variantId]));
        $verify->close();
    }

    /**
     * Both requests see no price and create one. The competing one commits before the request under test saves, so
     * its write re-reads the row inside the transaction and refuses; the primary key race (commit after that read)
     * is covered by DoctrineVariantPriceRepositoryTest.
     */
    public function testConcurrentFirstPricesGiveOneSuccessAndAConflict(): void
    {
        $variantId = (string) Uuid::v4();
        $this->committedVariantIds[] = $variantId;
        $competing = $this->handler($this->independentManager(), $variantId);
        $underTest = $this->handler($this->independentManager(), $variantId, static function () use ($competing, $variantId): void {
            $competing(SetVariantPrice::byStaff($variantId, 12000, null, 'sub-2', 'Jan Admin'));
        });

        try {
            $underTest(SetVariantPrice::byStaff($variantId, 11000, null, 'sub-1', 'Anna Admin'));
            self::fail('Expected PriceModifiedConcurrently.');
        } catch (PriceModifiedConcurrently) {
        }

        $verify = $this->independentConnection();
        self::assertSame(['gross_amount' => 12000, 'version' => 1], $verify->fetchAssociative('SELECT gross_amount, version FROM pricing_variant_price WHERE variant_id = ?', [$variantId]));
        self::assertSame([12000], $verify->fetchFirstColumn('SELECT gross_amount FROM pricing_price_history WHERE variant_id = ?', [$variantId]));
        $verify->close();
    }

    private static function queryBus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * A handler as one request: its own entity manager and connection, inside a transaction like the
     * doctrine_transaction middleware of command.bus.
     *
     * @return \Closure(SetVariantPrice): void
     */
    private function handler(EntityManagerInterface $entityManager, string $variantId, ?\Closure $afterRead = null): \Closure
    {
        $handler = new SetVariantPriceHandler(
            new InterleavingVariantPriceRepository(new DoctrineVariantPriceRepository($entityManager, new RecordingDomainEventPublisher()), $afterRead),
            new InMemoryVariantTaxClasses([$variantId => 'standard']),
            new PolishVatRates(),
            new DoctrinePromotionRepository($entityManager),
            new PostgresPromotionWriteLock($entityManager->getConnection()),
            new SystemClock(),
            new QueryBusCatalogCategories(self::queryBus()),
            new RecordingAuditTrail(),
        );

        return static function (SetVariantPrice $command) use ($entityManager, $handler): void {
            $entityManager->wrapInTransaction(static fn () => $handler($command));
        };
    }
}
