<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http\Export;

use App\Inventory\Application\Query\ExportWarehouses;
use App\Inventory\Application\Query\WarehouseExportPage;
use App\Inventory\Application\Query\WarehouseSummary;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the warehouses (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per warehouse, read from the
 * database by id ({@see ExportWarehouses}). Any staff role, as for the list (U2). A warehouse has no moment of creation and
 * is never deleted, so the pages have no time boundary. No snapshot: every page is its own short read.
 *
 * @implements ExportSource<WarehouseExportQuery>
 */
final class WarehouseExportSource implements ExportSource
{
    use HandleTrait;

    /** Attribute of StockVoter (Infrastructure): the source only knows its name. */
    private const string EXPORT_WAREHOUSES = 'EXPORT_WAREHOUSES';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'warehouses';
    }

    public function attribute(): string
    {
        return self::EXPORT_WAREHOUSES;
    }

    public function fileName(): string
    {
        return 'magazyny';
    }

    public function header(): array
    {
        return ['kod', 'nazwa', 'priorytet', 'ulica', 'kod_pocztowy', 'miejscowosc', 'osoba_kontaktowa', 'email', 'telefon', 'id_magazynu'];
    }

    public function filtersClass(): string
    {
        return WarehouseExportQuery::class;
    }

    public function check(object $filters): void
    {
        // The list has no filters.
    }

    public function describe(object $filters): array
    {
        return [];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $page = $this->handle(new ExportWarehouses($cursor, $limit));
        \assert($page instanceof WarehouseExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(WarehouseSummary $warehouse): array
    {
        return [$warehouse->code, $warehouse->name, $warehouse->priority, $warehouse->street, $warehouse->postalCode, $warehouse->city, $warehouse->contactPerson, $warehouse->email, $warehouse->phone, $warehouse->id];
    }
}
