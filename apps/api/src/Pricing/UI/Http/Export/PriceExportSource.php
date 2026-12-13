<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Pricing\Application\Port\CatalogSnapshots;
use App\Pricing\Application\Port\CategoryNotFound;
use App\Pricing\Application\Query\ExportPrices;
use App\Pricing\Application\Query\PriceExportPage;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of prices from the product list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per variant, the products from
 * a snapshot of Catalog's index in the order of the id and their variants in their order (E5); the prices are read from the
 * database with the page, so they may be newer than the snapshot. The gross price is in zloty with a decimal comma, empty
 * when the variant has none; the SKU is empty when the variant has none. The sort of the list is accepted and has no effect.
 *
 * @implements ExportSource<PriceExportQuery>
 */
final class PriceExportSource implements ExportSource
{
    use HandleTrait;

    /** Attribute of PriceVoter (Infrastructure): the source only knows its name. */
    private const string EXPORT_PRICES = 'EXPORT_PRICES';

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly CatalogSnapshots $snapshots,
    ) {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'prices';
    }

    public function attribute(): string
    {
        return self::EXPORT_PRICES;
    }

    public function fileName(): string
    {
        return 'ceny';
    }

    public function header(): array
    {
        return ['sku', 'produkt', 'wariant', 'cena_brutto', 'id_wariantu'];
    }

    public function filtersClass(): string
    {
        return PriceExportQuery::class;
    }

    public function check(object $filters): void
    {
        $this->categoryName($filters);
    }

    public function describe(object $filters): array
    {
        $labels = [];
        if (null !== $filters->term()) {
            $labels[] = 'Szukaj: '.$filters->term();
        }
        $category = $this->categoryName($filters);
        if (null !== $category) {
            $labels[] = 'Kategoria: '.$category;
        }
        if (null !== $filters->status) {
            $labels[] = 'Status: '.('draft' === $filters->status ? 'Szkic' : 'Opublikowany');
        }
        if ($filters->withoutImages()) {
            $labels[] = 'Zdjęcia: Bez zdjęć';
        }

        return [...$labels, ...$filters->offerLabels()];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $page = $this->handle(new ExportPrices($filters->term(), $filters->category, $filters->status, $filters->withoutImages(), $cursor, $limit, $filters->purchasable(), $filters->priceMinGrosze(), $filters->priceMaxGrosze(), $filters->brands()));
        \assert($page instanceof PriceExportPage);
        $rows = [];
        foreach ($page->items as $product) {
            foreach ($product->variants as $variant) {
                $rows[] = [$variant->sku, $product->name, $variant->label, null === $variant->price ? null : CsvFormat::amount($variant->price->gross), $variant->variantId];
            }
        }

        return new ExportPage($rows, $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        $this->snapshots->release($cursor);
    }

    /**
     * @throws ExportFilterNotFound when the category of the filters does not exist
     */
    private function categoryName(PriceExportQuery $filters): ?string
    {
        if (null === $filters->category) {
            return null;
        }
        try {
            return $this->snapshots->categoryName($filters->category);
        } catch (CategoryNotFound $e) {
            throw new ExportFilterNotFound($e->getMessage());
        }
    }
}
