<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\Query\ExportReturnRequests;
use App\Ordering\Application\Query\ReturnRequestExportPage;
use App\Ordering\Application\Query\ReturnRequestSearch;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\ReturnRequestKind;
use App\Ordering\Domain\ReturnRequestStatus;
use App\Ordering\UI\Http\BackofficeOrderAttributes;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the list of the return and complaint requests (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a
 * row per request with the filters of the list, read from the database by (submitted_at, id) in the order of the list
 * ({@see ExportReturnRequests}); only the requests submitted at or before the start of the job (E4). No snapshot: every
 * page is its own short read.
 *
 * @implements ExportSource<ReturnRequestExportQuery>
 */
final class ReturnRequestExportSource implements ExportSource
{
    use HandleTrait;

    /** The names in the panel (apps/admin/src/return-requests/format.ts). */
    private const array KIND_LABELS = ['withdrawal' => 'Zwrot', 'complaint' => 'Reklamacja'];
    private const array REASON_LABELS = [
        'changed_mind' => 'Rezygnuję z zakupu',
        'wrong_size' => 'Nie pasuje rozmiar',
        'not_as_expected' => 'Produkt nie spełnia oczekiwań',
        'damaged' => 'Produkt uszkodzony',
        'defective' => 'Produkt wadliwy',
        'not_as_described' => 'Niezgodny z opisem',
        'wrong_item' => 'Otrzymano inny produkt',
        'other' => 'Inny powód',
    ];
    private const array STATUS_LABELS = ['submitted' => 'Zgłoszone', 'accepted' => 'Przyjęte', 'rejected' => 'Odrzucone'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'return_requests';
    }

    public function attribute(): string
    {
        return BackofficeOrderAttributes::EXPORT_RETURN_REQUESTS;
    }

    public function fileName(): string
    {
        return 'zgloszenia';
    }

    public function header(): array
    {
        return ['zamowienie', 'numer', 'rodzaj', 'powod', 'sztuk', 'status', 'zgloszone', 'rozpatrzone', 'id_zgloszenia'];
    }

    public function filtersClass(): string
    {
        return ReturnRequestExportQuery::class;
    }

    public function check(object $filters): void
    {
        // Every filter is checked by the validation of the class; none names a record (a number not found lists nothing).
    }

    public function describe(object $filters): array
    {
        $labels = [];
        if (\is_string($filters->status)) {
            $labels[] = 'Status: '.(self::STATUS_LABELS[$filters->status] ?? $filters->status);
        }
        if (\is_string($filters->kind)) {
            $labels[] = 'Rodzaj: '.(self::KIND_LABELS[$filters->kind] ?? $filters->kind);
        }
        if (\is_string($filters->q)) {
            $search = ReturnRequestSearch::parse($filters->q);
            $labels[] = 'Numer: '.(null === $search->sequence ? $search->orderNumber : ReturnRequestView::number($search->orderNumber, $search->sequence));
        }
        if (\is_string($filters->customerId)) {
            $labels[] = 'Klient: '.$filters->customerId;
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only the values of the list.
        $page = $this->handle(new ExportReturnRequests(
            \is_string($filters->status) ? ReturnRequestStatus::from($filters->status) : null,
            \is_string($filters->kind) ? ReturnRequestKind::from($filters->kind) : null,
            $startedAt,
            $cursor,
            $limit,
            // The validation has accepted only a number.
            \is_string($filters->q) ? ReturnRequestSearch::parse($filters->q) : null,
            \is_string($filters->customerId) ? $filters->customerId : null,
        ));
        \assert($page instanceof ReturnRequestExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(ListedReturnRequest $request): array
    {
        return [
            $request->orderNumber,
            ReturnRequestView::number($request->orderNumber, $request->sequence),
            self::KIND_LABELS[$request->kind] ?? $request->kind,
            null === $request->reason ? null : (self::REASON_LABELS[$request->reason] ?? $request->reason),
            $request->pieces,
            self::STATUS_LABELS[$request->status] ?? $request->status,
            CsvFormat::polishTime($request->submittedAt),
            null === $request->decidedAt ? null : CsvFormat::polishTime($request->decidedAt),
            $request->id,
        ];
    }
}
