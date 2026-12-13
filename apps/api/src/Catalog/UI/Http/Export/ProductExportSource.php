<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Export;

use App\Catalog\Application\Query\BackofficeCategoryView;
use App\Catalog\Application\Query\GetBackofficeCategory;
use App\Catalog\Application\Query\GetProductExportRecords;
use App\Catalog\Application\Query\ProductExportRecord;
use App\Catalog\Application\Query\ProductSnapshotPage;
use App\Catalog\Application\Query\ReadProductSnapshot;
use App\Catalog\Application\Query\ReleaseProductSnapshot;
use App\Catalog\Domain\Category\CategoryNotFound;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\VariantAxes;
use App\Catalog\UI\Http\BackofficeProductsQuery;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the product list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): the file of the product import
 * (I5), a row per variant with the fields of the product repeated, and one row with empty cells of the variant for a product
 * without variants. The ids come from a snapshot of the search index in the order of the id (E5), the rows from the database
 * by the ids of the page; a product deleted after the snapshot was opened is left out. The sort of the list is accepted and
 * has no effect: the file is in the order of the id (E6).
 *
 * @implements ExportSource<ProductExportQuery>
 */
final class ProductExportSource implements ExportSource
{
    use HandleTrait;

    /** Attribute of ProductVoter (Infrastructure): the source only knows its name. */
    private const string EXPORT_PRODUCTS = 'EXPORT_PRODUCTS';

    private const array STATUS_LABELS = ['draft' => 'szkic', 'published' => 'opublikowany'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'products';
    }

    public function attribute(): string
    {
        return self::EXPORT_PRODUCTS;
    }

    public function fileName(): string
    {
        return 'produkty';
    }

    public function header(): array
    {
        $parameters = [];
        foreach (range(1, ProductParameters::MAX_PARAMETERS) as $number) {
            $parameters[] = 'parametr_'.$number.'_nazwa';
            $parameters[] = 'parametr_'.$number.'_wartosc';
        }
        $axes = [];
        foreach (range(1, VariantAxes::MAX_AXES) as $number) {
            $axes[] = 'os_'.$number;
            $axes[] = 'wartosc_'.$number;
        }

        return [
            'kod_produktu', 'nazwa', 'marka', 'krotki_opis', 'opis', 'status', 'klasa_podatkowa', 'kategoria_glowna', 'kategorie_dodatkowe',
            ...$parameters,
            ...$axes,
            'sku', 'ean', 'id_produktu', 'id_wariantu',
        ];
    }

    public function filtersClass(): string
    {
        return ProductExportQuery::class;
    }

    public function check(object $filters): void
    {
        $this->category($filters);
    }

    public function describe(object $filters): array
    {
        $labels = [];
        if (null !== $filters->term()) {
            $labels[] = 'Szukaj: '.$filters->term();
        }
        $category = $this->category($filters);
        if (null !== $category) {
            $labels[] = 'Kategoria: '.$category->name;
        }
        if (null !== $filters->status) {
            $labels[] = 'Status: '.('draft' === $filters->status ? 'Szkic' : 'Opublikowany');
        }
        if ('none' === $filters->images) {
            $labels[] = 'Zdjęcia: Bez zdjęć';
        }
        if (null !== $filters->availability) {
            $labels[] = 'Dostępność: '.(BackofficeProductsQuery::AVAILABLE === $filters->availability ? 'Dostępne' : 'Niedostępne');
        }
        if (null !== $filters->priceMin || null !== $filters->priceMax) {
            $labels[] = 'Cena: '.self::priceRange($filters->priceMin, $filters->priceMax);
        }
        if ([] !== $filters->brands()) {
            $labels[] = 'Marka: '.implode(', ', $filters->brands());
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        /** @var ProductSnapshotPage $snapshot */
        $snapshot = $this->handle(new ReadProductSnapshot($filters->term(), $filters->category, $filters->status, 'none' === $filters->images, $cursor, $limit, $filters->offer()));
        $rows = [];
        foreach (array_chunk($snapshot->productIds, GetProductExportRecords::MAX_IDS) as $ids) {
            /** @var list<ProductExportRecord> $records */
            $records = $this->handle(new GetProductExportRecords($ids));
            foreach ($records as $record) {
                $rows = [...$rows, ...self::rows($record)];
            }
        }

        return new ExportPage($rows, $snapshot->cursor, $snapshot->ended);
    }

    public function close(array $cursor): void
    {
        $this->handle(new ReleaseProductSnapshot($cursor));
    }

    /**
     * @return list<list<string>>
     */
    private static function rows(ProductExportRecord $record): array
    {
        $product = [
            $record->code, $record->name, $record->brand, $record->shortDescription, $record->description,
            self::STATUS_LABELS[$record->status] ?? $record->status, $record->taxClass, $record->mainCategory, implode('|', $record->additionalCategories),
        ];
        foreach (range(0, ProductParameters::MAX_PARAMETERS - 1) as $position) {
            $parameter = $record->parameters[$position] ?? null;
            $product[] = $parameter->name ?? '';
            $product[] = $parameter->value ?? '';
        }

        if ([] === $record->variants) {
            return [[...$product, ...array_fill(0, 2 * VariantAxes::MAX_AXES + 2, ''), $record->id, '']];
        }
        $rows = [];
        foreach ($record->variants as $variant) {
            $options = [];
            foreach (range(0, VariantAxes::MAX_AXES - 1) as $position) {
                $axis = $record->variantAxes[$position] ?? null;
                $options[] = $axis ?? '';
                $options[] = null === $axis ? '' : ($variant->optionValues[$position] ?? '');
            }
            $rows[] = [...$product, ...$options, $variant->sku, $variant->ean, $record->id, $variant->id];
        }

        return $rows;
    }

    private static function priceRange(?string $min, ?string $max): string
    {
        $amount = static fn (string $grosze): string => CsvFormat::amount((int) $grosze).' zł';
        if (null === $max) {
            return 'od '.$amount((string) $min);
        }

        return null === $min ? 'do '.$amount($max) : $amount($min).' – '.$amount($max);
    }

    /**
     * @throws ExportFilterNotFound when the category of the filters does not exist
     */
    private function category(ProductExportQuery $filters): ?BackofficeCategoryView
    {
        if (null === $filters->category) {
            return null;
        }
        try {
            /** @var BackofficeCategoryView */
            return $this->handle(new GetBackofficeCategory($filters->category));
        } catch (CategoryNotFound $e) {
            throw new ExportFilterNotFound($e->getMessage());
        }
    }
}
