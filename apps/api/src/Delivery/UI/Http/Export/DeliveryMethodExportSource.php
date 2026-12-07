<?php

declare(strict_types=1);

namespace App\Delivery\UI\Http\Export;

use App\Delivery\Application\Query\DeliveryMethodExportPage;
use App\Delivery\Application\Query\DeliveryMethodView;
use App\Delivery\Application\Query\ExportDeliveryMethods;
use App\Delivery\UI\Http\DeliveryAttributes;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the delivery methods (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per method, active and
 * inactive, read from the database by id ({@see ExportDeliveryMethods}); only the methods created at or before the start of
 * the job (E4). Only an administrator, as for the list (U2). No snapshot: every page is its own short read.
 *
 * @implements ExportSource<DeliveryMethodExportQuery>
 */
final class DeliveryMethodExportSource implements ExportSource
{
    use HandleTrait;

    /** The names of the states in the panel (apps/admin/src/views/DeliveryMethodsView.vue). */
    private const string ACTIVE_LABEL = 'Aktywna';
    private const string INACTIVE_LABEL = 'Nieaktywna';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'delivery_methods';
    }

    public function attribute(): string
    {
        return DeliveryAttributes::EXPORT_DELIVERY_METHODS;
    }

    public function fileName(): string
    {
        return 'metody-dostawy';
    }

    public function header(): array
    {
        return ['nazwa', 'cena', 'darmowa_od', 'kolejnosc', 'status', 'id_metody'];
    }

    public function filtersClass(): string
    {
        return DeliveryMethodExportQuery::class;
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
        $page = $this->handle(new ExportDeliveryMethods($startedAt, $cursor, $limit));
        \assert($page instanceof DeliveryMethodExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(DeliveryMethodView $method): array
    {
        return [
            $method->name,
            CsvFormat::amount($method->priceGross),
            null === $method->freeFromGross ? null : CsvFormat::amount($method->freeFromGross),
            $method->position,
            $method->active ? self::ACTIVE_LABEL : self::INACTIVE_LABEL,
            $method->id,
        ];
    }
}
