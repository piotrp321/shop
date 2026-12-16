<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\ExportSalesDays;
use App\Ordering\Application\Query\SalesDay;
use App\Ordering\UI\Http\SalesReportQuery;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the sales report (docs/features/sales-reports/spec.md, "Eksport CSV"): a row per day of the range, also
 * one without sales, with the metrics of the report (the average is empty on a day without orders). The cursor is the last day written. The read models have no
 * moment of creation, so there is no bound of the start of the job (E4): a day read later may hold newer payments.
 *
 * @implements ExportSource<SalesReportQuery>
 */
final class SalesReportExportSource implements ExportSource
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'sales_report';
    }

    public function attribute(): string
    {
        return PermissionCatalog::REPORTS_SALES_VIEW;
    }

    public function fileName(): string
    {
        return 'raport-sprzedazy';
    }

    public function header(): array
    {
        return ['dzien', 'zamowienia', 'sztuki', 'sprzedaz_netto', 'sprzedaz_brutto', 'srednia_wartosc_zamowienia_brutto', 'zwroty_netto', 'zwroty_brutto', 'po_zwrotach_netto', 'po_zwrotach_brutto'];
    }

    public function filtersClass(): string
    {
        return SalesReportQuery::class;
    }

    public function check(object $filters): void
    {
        // Both days are checked by the validation of the class; none names a record.
    }

    public function describe(object $filters): array
    {
        return ['Od: '.$filters->from(), 'Do: '.$filters->to()];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $after = $cursor['day'] ?? null;
        \assert(null === $after || \is_string($after));
        /** @var list<SalesDay> $days */
        $days = $this->handle(new ExportSalesDays($filters->from(), $filters->to(), $after, $limit));
        $last = [] === $days ? $after : $days[array_key_last($days)]->day;

        return new ExportPage(array_map(self::row(...), $days), ['day' => $last], null === $last || $last >= $filters->to());
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(SalesDay $day): array
    {
        $totals = $day->totals;

        return [
            $day->day,
            $totals->orderCount,
            $totals->quantity,
            CsvFormat::amount($totals->net),
            CsvFormat::amount($totals->gross),
            null === $totals->averageOrderGross ? null : CsvFormat::amount($totals->averageOrderGross),
            CsvFormat::amount($totals->refundNet),
            CsvFormat::amount($totals->refundGross),
            CsvFormat::amount($totals->netAfterRefunds),
            CsvFormat::amount($totals->grossAfterRefunds),
        ];
    }
}
