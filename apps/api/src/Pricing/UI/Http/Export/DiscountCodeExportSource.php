<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Query\DiscountCodeExportPage;
use App\Pricing\Application\Query\DiscountCodeView;
use App\Pricing\Application\Query\ExportDiscountCodes;
use App\Pricing\Domain\DiscountCode\DiscountCodeStatus;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the discount code list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per code with the
 * filters of the list, read from the database by id ({@see ExportDiscountCodes}); only the codes created at or before the
 * start of the job (E4), with their status at it. The discount is the percent with `%` ("10%") or the amount in zloty with a
 * decimal comma ("50,00"), as the panel shows it without the currency; the minimum is an amount, empty without one; the end
 * and the limit are empty when the code has none; the uses are the active ones, as the list counts them. No snapshot:
 * every page is its own short read.
 *
 * @implements ExportSource<DiscountCodeExportQuery>
 */
final class DiscountCodeExportSource implements ExportSource
{
    use HandleTrait;

    /** The names of the statuses in the panel (apps/admin/src/discount-codes/format.ts). */
    private const array STATUS_LABELS = [
        'disabled' => 'Wyłączony',
        'planned' => 'Zaplanowany',
        'active' => 'Aktywny',
        'expired' => 'Wygasły',
    ];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'discount_codes';
    }

    public function attribute(): string
    {
        return PermissionCatalog::MARKETING_DISCOUNT_CODES_EXPORT;
    }

    public function fileName(): string
    {
        return 'kody-rabatowe';
    }

    public function header(): array
    {
        return ['kod', 'rabat', 'minimum', 'poczatek', 'koniec', 'uzycia', 'limit_uzyc', 'status', 'id_kodu'];
    }

    public function filtersClass(): string
    {
        return DiscountCodeExportQuery::class;
    }

    public function check(object $filters): void
    {
        // Every filter is checked by the validation of the class; none names a record.
    }

    public function describe(object $filters): array
    {
        $list = $filters->list();
        $labels = [];
        $status = $list->statusFilter();
        if (null !== $status) {
            $labels[] = 'Status: '.(self::STATUS_LABELS[$status] ?? $status);
        }
        $prefix = $list->codePrefix();
        if (null !== $prefix) {
            $labels[] = 'Szukaj: '.$prefix;
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only the texts of the list here.
        $list = $filters->list();
        $status = $list->statusFilter();
        $page = $this->handle(new ExportDiscountCodes(
            null === $status ? null : DiscountCodeStatus::from($status),
            $list->codePrefix(),
            $startedAt,
            $cursor,
            $limit,
        ));
        \assert($page instanceof DiscountCodeExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(DiscountCodeView $code): array
    {
        return [
            $code->code,
            DiscountKind::Percent === $code->kind ? $code->value.'%' : CsvFormat::amount($code->value),
            null === $code->minimumOrderGross ? null : CsvFormat::amount($code->minimumOrderGross),
            CsvFormat::polishTime($code->startsAt),
            null === $code->endsAt ? null : CsvFormat::polishTime($code->endsAt),
            $code->activeUses,
            $code->usageLimit,
            self::STATUS_LABELS[$code->status->value],
            $code->id,
        ];
    }
}
