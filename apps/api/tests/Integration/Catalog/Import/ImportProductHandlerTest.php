<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Import;

use App\Catalog\Application\Command\ImportProduct;
use App\Catalog\Application\Command\ProductImport;
use App\Catalog\Domain\Product\ProductModifiedConcurrently;
use App\Catalog\Domain\Product\ProductNotPublishable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * ImportProduct (docs/features/csv-transfer/spec.md, I6, D6): one product in one transaction by the rules of the
 * aggregate, with the version read in it.
 */
final class ImportProductHandlerTest extends KernelTestCase
{
    use ProductImportFixtures;

    protected function setUp(): void
    {
        $this->setUpImport();
    }

    public function testAVariantAddedSinceTheReadOfTheCallerIsAConflictAndNothingIsSaved(): void
    {
        $id = $this->createProduct('ZMIANA-1', ['Rozmiar'], [['values' => ['M'], 'sku' => 'ZMIANA-1-M'], ['values' => ['L'], 'sku' => 'ZMIANA-1-L']]);
        $kept = $this->connection->fetchOne('SELECT id FROM catalog_product_variant WHERE sku = ?', ['ZMIANA-1-M']);
        \assert(\is_string($kept));
        $version = $this->product($id)['version'];

        try {
            $this->dispatch($this->command($id, true, 'ZMIANA-1', ['Rozmiar'], [['id' => $kept, 'values' => ['S'], 'sku' => 'ZMIANA-1-M', 'ean' => '']]));
            self::fail('Expected ProductModifiedConcurrently.');
        } catch (ProductModifiedConcurrently) {
        }
        self::assertSame($version, $this->product($id)['version']);
    }

    public function testAProductWrittenSinceTheReadOfTheCallerIsAConflictAndNothingIsSaved(): void
    {
        $id = $this->createProduct('ZMIANA-2');
        $variant = $this->connection->fetchOne('SELECT id FROM catalog_product_variant WHERE sku = ?', ['ZMIANA-2-1']);
        \assert(\is_string($variant));
        $version = $this->product($id)['version'];
        \assert(\is_int($version));
        $variants = [['id' => $variant, 'values' => [], 'sku' => 'ZMIANA-2-1', 'ean' => '']];

        try {
            $this->dispatch($this->command($id, true, 'ZMIANA-2', [], $variants, version: $version - 1));
            self::fail('Expected ProductModifiedConcurrently.');
        } catch (ProductModifiedConcurrently) {
        }
        self::assertSame($version, $this->product($id)['version']);
        self::assertSame(ProductImport::UNCHANGED, $this->dispatch($this->command($id, true, 'ZMIANA-2', [], $variants, version: $version)));
    }

    public function testANewProductIsCreatedAsADraftAndItsPublicationNeedsAnImage(): void
    {
        try {
            $this->dispatch($this->command(Uuid::v7()->toRfc4122(), false, 'NOWY-3', [], [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'NOWY-3-1', 'ean' => '']], 'published'));
            self::fail('Expected ProductNotPublishable.');
        } catch (ProductNotPublishable) {
        }
        self::assertNull($this->productIdOfCode('NOWY-3'));

        $id = Uuid::v7()->toRfc4122();
        self::assertSame(ProductImport::CREATED, $this->dispatch($this->command($id, false, 'NOWY-3', [], [['id' => Uuid::v7()->toRfc4122(), 'values' => [], 'sku' => 'NOWY-3-1', 'ean' => '']])));
        self::assertSame(['draft', 'NOWY-3'], [$this->product($id)['status'], $this->product($id)['code']]);
    }

    /**
     * @param list<string>                                                            $axes
     * @param list<array{id: string, values: list<string>, sku: string, ean: string}> $variants
     * @param 'draft'|'published'                                                     $status
     */
    private function command(string $id, bool $exists, string $code, array $axes, array $variants, string $status = 'draft', ?int $version = null): ImportProduct
    {
        return new ImportProduct($id, $exists, $code, 'Produkt '.$code, '', '', '', '', [], $this->child, [], 'standard', $status, $axes, $variants, Uuid::v4()->toRfc4122(), $version);
    }

    private function dispatch(ImportProduct $command): mixed
    {
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);

        return $bus->dispatch($command)->last(HandledStamp::class)?->getResult();
    }
}
