<?php

declare(strict_types=1);

namespace App\Tests\Integration\Pricing\Import;

use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Pricing\UI\Http\Import\PriceImportApplier;
use App\Shared\Infrastructure\Import\ImportCheck;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The check of a CSV import of prices (docs/features/csv-transfer/spec.md, I3, I7) on shop_test with the real queries;
 * the endpoint and the application are covered by ImportsEndpointTest.
 */
final class PriceImportApplierTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $entityManager;
    private PriceImportApplier $applier;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $queryBus = self::getContainer()->get('query.bus');
        $commandBus = self::getContainer()->get('command.bus');
        \assert($queryBus instanceof MessageBusInterface && $commandBus instanceof MessageBusInterface);
        $this->applier = new PriceImportApplier($queryBus, $commandBus);
    }

    public function testTheCheckFindsTheSkuOfTheCodeZero(): void
    {
        $this->variant('0');
        $this->variant('CENA-0');

        $checks = $this->applier->check([
            new ImportUnit([2 => ['sku' => '0', 'cena_brutto' => '12,30']]),
            new ImportUnit([3 => ['sku' => 'CENA-0', 'cena_brutto' => '12,30']]),
        ]);

        self::assertSame([[], []], array_map(static fn (ImportCheck $check): array => $check->errors, $checks));
        self::assertSame([ImportOutcome::Changed, ImportOutcome::Changed], array_map(static fn (ImportCheck $check): ?ImportOutcome => $check->outcome, $checks));
    }

    private function variant(string $sku): void
    {
        $category = CategoryFactory::createOne(['id' => Uuid::v7()->toRfc4122()]);
        new DoctrineCategoryRepository($this->entityManager, new SystemClock())->save($category);
        $product = ProductFactory::createOne([
            'mainCategory' => $category, 'variantAxes' => ['Kolor'],
            'variants' => [['id' => Uuid::v7()->toRfc4122(), 'values' => ['zielony'], 'sku' => $sku]],
        ]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());
    }
}
