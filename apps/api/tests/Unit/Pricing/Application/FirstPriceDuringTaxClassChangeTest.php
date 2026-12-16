<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Application;

use App\Pricing\Application\Command\SetVariantPrice;
use App\Pricing\Application\Command\SetVariantPriceHandler;
use App\Pricing\Application\Port\VariantTaxClasses;
use App\Pricing\Application\TaxReconciliation\ReconcileVariantPriceClass;
use App\Pricing\Application\TaxReconciliation\RepriceProductPrices;
use App\Pricing\Application\TaxReconciliation\TaxClassChangedWhileRepricing;
use App\Pricing\Domain\Price\PriceChangeSource;
use App\Pricing\Domain\Price\ProductId;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Price\VariantPriceChanged;
use App\Pricing\Domain\Tax\PolishVatRates;
use App\Pricing\Domain\Tax\TaxClass;
use App\Pricing\Infrastructure\Catalog\ReconcileClassOnPriceChange;
use App\Tests\Support\Audit\RecordingAuditTrail;
use App\Tests\Unit\Pricing\FixedPricingClock;
use App\Tests\Unit\Pricing\InMemoryCatalogCategories;
use App\Tests\Unit\Pricing\InMemoryPersistenceSession;
use App\Tests\Unit\Pricing\InMemoryProductDirectory;
use App\Tests\Unit\Pricing\InMemoryPromotionRepository;
use App\Tests\Unit\Pricing\InMemoryVariantPriceRepository;
use App\Tests\Unit\Pricing\RecordingPromotionWriteLock;
use PHPUnit\Framework\TestCase;

/**
 * #642: the first price of a variant takes the class of its product from Catalog before it is written. When the class
 * changes in between and the repricing after that change reads the prices before the first price is committed, the
 * repricing finds nothing and the first price is written in the old class. The VariantPriceChanged of the first price
 * is handled after its commit, so its check reads the class Catalog has then and reprices it.
 */
final class FirstPriceDuringTaxClassChangeTest extends TestCase
{
    private const string PRODUCT = '0192f0c4-7c1a-7c4e-9a6e-000000000001';
    private const string VARIANT = '0192f0c4-7c1a-7c4e-9a6e-000000000011';

    public function testAFirstPriceWrittenInTheOldClassIsRepricedByTheCheckOfItsChange(): void
    {
        $rates = new PolishVatRates();
        $prices = new InMemoryVariantPriceRepository();
        $session = new InMemoryPersistenceSession();
        $directory = new InMemoryProductDirectory()->withVariants(self::PRODUCT, [self::VARIANT => 'czarne'])->withTaxClass(self::PRODUCT, 'standard');
        $classes = new class($directory) implements VariantTaxClasses {
            /** @var list<\Closure(): void> */
            public array $afterReads = [];

            public function __construct(private readonly InMemoryProductDirectory $directory)
            {
            }

            public function taxClassOf(VariantId $variantId): ?TaxClass
            {
                $class = $this->directory->taxClassOf(ProductId::fromString(FirstPriceDuringTaxClassChangeTest::productOf()))?->taxClass;
                $after = array_shift($this->afterReads);
                if (null !== $after) {
                    $after();
                }

                return $class;
            }
        };
        $reprice = new RepriceProductPrices($prices, $directory, $rates, $session);
        // The class changes in Catalog after the first price read it, and the repricing of that change runs before
        // the first price is written.
        $classes->afterReads[] = static function () use ($directory, $reprice): void {
            $directory->withTaxClass(self::PRODUCT, 'printed_book');
            self::assertSame([], $reprice(ProductId::fromString(self::PRODUCT)), 'the repricing finds no price yet');
        };
        $handler = new SetVariantPriceHandler($prices, $classes, $rates, new InMemoryPromotionRepository(), new RecordingPromotionWriteLock(), new FixedPricingClock('2026-12-10T12:00:00Z'), new InMemoryCatalogCategories(), new RecordingAuditTrail());

        $handler(SetVariantPrice::byStaff(self::VARIANT, 5490, null, 'sub-1', 'Anna Admin'));

        self::assertSame('standard', $this->classOf($prices), 'the race: the first price is written in the old class');

        $check = new ReconcileClassOnPriceChange(new ReconcileVariantPriceClass($prices, $classes, $rates, $session));
        $check(new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable('2026-12-10T12:00:00Z')));

        self::assertSame('printed_book', $this->classOf($prices));
        $price = $prices->find(VariantId::fromString(self::VARIANT));
        self::assertNotNull($price);
        self::assertSame([5490, 500], [$price->breakdown()->gross()->amount(), $price->breakdown()->rate()->basisPoints()]);
    }

    public function testAClassChangedBackWhileTheCheckSavesThePriceRetriesTheCheck(): void
    {
        $rates = new PolishVatRates();
        $prices = new InMemoryVariantPriceRepository();
        $session = new InMemoryPersistenceSession();
        $directory = new InMemoryProductDirectory()->withVariants(self::PRODUCT, [self::VARIANT => 'czarne'])->withTaxClass(self::PRODUCT, 'standard');
        $classes = new class($directory) implements VariantTaxClasses {
            /** @var list<\Closure(): void> */
            public array $afterReads = [];

            public function __construct(private readonly InMemoryProductDirectory $directory)
            {
            }

            public function taxClassOf(VariantId $variantId): ?TaxClass
            {
                $class = $this->directory->taxClassOf(ProductId::fromString(FirstPriceDuringTaxClassChangeTest::productOf()))?->taxClass;
                $after = array_shift($this->afterReads);
                if (null !== $after) {
                    $after();
                }

                return $class;
            }
        };
        $handler = new SetVariantPriceHandler($prices, $classes, $rates, new InMemoryPromotionRepository(), new RecordingPromotionWriteLock(), new FixedPricingClock('2026-12-10T12:00:00Z'), new InMemoryCatalogCategories(), new RecordingAuditTrail());
        $handler(SetVariantPrice::byStaff(self::VARIANT, 5490, null, 'sub-1', 'Anna Admin'));
        $directory->withTaxClass(self::PRODUCT, 'printed_book');
        $reprice = new RepriceProductPrices($prices, $directory, $rates, $session);
        // The check reads printed_book; before its save the class changes back to standard and the repricing of that
        // change finds the price still in standard.
        $classes->afterReads[] = static function () use ($directory, $reprice): void {
            $directory->withTaxClass(self::PRODUCT, 'standard');
            self::assertSame([], $reprice(ProductId::fromString(self::PRODUCT)), 'the repricing finds the price in its class');
        };
        $check = new ReconcileClassOnPriceChange(new ReconcileVariantPriceClass($prices, $classes, $rates, $session));
        $event = new VariantPriceChanged(self::VARIANT, PriceChangeSource::Staff, new \DateTimeImmutable('2026-12-10T12:00:00Z'));

        try {
            $check($event);
            self::fail('the check is to be retried');
        } catch (TaxClassChangedWhileRepricing) {
        }
        $check($event);

        self::assertSame('standard', $this->classOf($prices));
    }

    public static function productOf(): string
    {
        return self::PRODUCT;
    }

    private function classOf(InMemoryVariantPriceRepository $prices): string
    {
        $price = $prices->find(VariantId::fromString(self::VARIANT));
        self::assertNotNull($price);

        return $price->taxClass()->toString();
    }
}
