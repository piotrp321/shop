<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Import;

use App\Catalog\Application\Command\CreateProduct;
use App\Catalog\Application\Event\ProductChanged;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\UI\Http\Import\ProductImportApplier;
use App\Catalog\UI\Http\Import\ProductImportRow;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportUnit;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * The data of the tests of the product import on shop_test (rolled back after each test): a category tree of the test
 * (`odziez-<suffix>` with `koszulki`, and `promocje-<suffix>`), products created by the command of the panel, units of
 * rows of the format of products (I5) and the reads of the result.
 */
trait ProductImportFixtures
{
    private Connection $connection;
    private ProductImportApplier $applier;
    private string $root;
    private string $child;
    private string $extra;
    /** A root category whose path sorts before the one of $extra while its id sorts after it. */
    private string $first;
    private string $rootPath;
    private string $childPath;
    private string $extraPath;

    abstract protected static function getContainer(): ContainerInterface;

    private function setUpImport(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $applier = self::getContainer()->get(ProductImportApplier::class);
        \assert($applier instanceof ProductImportApplier);
        $this->applier = $applier;

        $this->root = Uuid::v4()->toRfc4122();
        $this->child = Uuid::v4()->toRfc4122();
        [$this->extra, $this->first] = [Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122()];
        if (strcmp($this->first, $this->extra) < 0) {
            [$this->extra, $this->first] = [$this->first, $this->extra];
        }
        $suffix = substr($this->root, 0, 8);
        $this->rootPath = 'odziez-'.$suffix;
        $this->childPath = $this->rootPath.'/koszulki';
        $this->extraPath = 'promocje-'.$suffix;
        $this->connection->executeStatement(
            'INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES
                (:root, :rootName, :rootSlug, :rootPath, NULL, 900, 1),
                (:child, \'Koszulki\', \'koszulki\', :childPath, :root, 0, 1),
                (:extra, \'Promocje\', :extraSlug, :extraPath, NULL, 901, 1),
                (:first, \'Akcesoria\', :firstSlug, :firstPath, NULL, 902, 1)',
            [
                'root' => $this->root, 'rootName' => 'Odzież '.$suffix, 'rootSlug' => $this->rootPath, 'rootPath' => '/'.$this->root.'/',
                'child' => $this->child, 'childPath' => '/'.$this->root.'/'.$this->child.'/',
                'extra' => $this->extra, 'extraSlug' => $this->extraPath, 'extraPath' => '/'.$this->extra.'/',
                'first' => $this->first, 'firstSlug' => 'akcesoria-'.$suffix, 'firstPath' => '/'.$this->first.'/',
            ],
        );
    }

    /**
     * @param list<string>                                   $axes
     * @param list<array{values: list<string>, sku: string}> $variants
     * @param list<array{name: string, value: string}>       $parameters
     * @param list<string>                                   $additionalCategories
     */
    private function createProduct(string $code, array $axes = [], array $variants = [], ProductStatus $status = ProductStatus::Draft, array $parameters = [], string $brand = '', array $additionalCategories = []): string
    {
        $id = Uuid::v7()->toRfc4122();
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new CreateProduct(
            $id, 'Produkt '.$code, '', '', $brand, '', $parameters, $this->child, $additionalCategories, 'standard', [], $axes,
            array_map(static fn (array $variant): array => ['id' => Uuid::v7()->toRfc4122(), 'values' => $variant['values'], 'sku' => $variant['sku'], 'ean' => ''], [] === $variants ? [['values' => [], 'sku' => $code.'-1']] : $variants),
            $status, null, $code,
        ));

        return $id;
    }

    /**
     * A unit of rows; each row has the given cells only (a column it lacks is a column the file lacks).
     *
     * @param non-empty-list<array<string, string>> $rows
     */
    private static function unit(array $rows): ImportUnit
    {
        $numbered = [];
        foreach ($rows as $index => $row) {
            $numbered[$index + 2] = $row;
        }

        return new ImportUnit($numbered);
    }

    /**
     * A row of every column of the format, empty but for the given cells.
     *
     * @param array<string, string> $cells
     *
     * @return array<string, string>
     */
    private static function fullRow(array $cells): array
    {
        return [...array_fill_keys(['kod_produktu', ...ProductImportRow::optionalColumns(), 'sku'], ''), ...$cells];
    }

    private static function author(?string $importId = null): ImportAuthor
    {
        return new ImportAuthor(Uuid::v4()->toRfc4122(), 'Anna Nowak', $importId ?? Uuid::v4()->toRfc4122());
    }

    /**
     * @return array<string, mixed>
     */
    private function product(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM catalog_product WHERE id = ?', [$id]);
        \assert(\is_array($row));

        return $row;
    }

    private function productIdOfCode(string $code): ?string
    {
        $id = $this->connection->fetchOne('SELECT id FROM catalog_product WHERE code = ?', [$code]);

        return \is_string($id) ? $id : null;
    }

    /**
     * @return list<array{sku: string, values: string}>
     */
    private function variants(string $productId): array
    {
        /** @var list<array{sku: string, values: string}> */
        return $this->connection->fetchAllAssociative('SELECT sku, CAST(option_values AS text) AS values FROM catalog_product_variant WHERE product_id = ? ORDER BY position', [$productId]);
    }

    /** The ProductChanged the outbox (in memory in the test kernel) holds for the product. */
    private function changes(string $productId): int
    {
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        \assert($outbox instanceof InMemoryTransport);

        return \count(array_filter($outbox->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof ProductChanged && $envelope->getMessage()->productId === $productId));
    }
}
