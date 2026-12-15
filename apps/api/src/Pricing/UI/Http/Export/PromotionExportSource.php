<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Query\ExportPromotions;
use App\Pricing\Application\Query\PromotionExportPage;
use App\Pricing\Application\Query\PromotionListItem;
use App\Pricing\Domain\Promotion\PromotionStatus;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the promotion list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per promotion with the
 * status filter of the list, read from the database by id ({@see ExportPromotions}); only the promotions created at or
 * before the start of the job (E4), with their status at it. No snapshot: every page is its own short read.
 *
 * @implements ExportSource<PromotionExportQuery>
 */
final class PromotionExportSource implements ExportSource
{
    use HandleTrait;

    /** The names of the statuses in the panel (apps/admin/src/promotions/format.ts). */
    private const array STATUS_LABELS = [
        'planned' => 'Zaplanowana',
        'active' => 'Aktywna',
        'ended' => 'Zakończona',
    ];

    /** The names of the types in the panel. */
    private const array TYPE_LABELS = ['catalog' => 'Katalogowa', 'cart' => 'Koszykowa'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'promotions';
    }

    public function attribute(): string
    {
        return PermissionCatalog::MARKETING_PROMOTIONS_EXPORT;
    }

    public function fileName(): string
    {
        return 'promocje';
    }

    public function header(): array
    {
        return ['nazwa', 'rodzaj', 'obnizka', 'kategoria', 'minimum_zamowienia', 'poczatek', 'koniec', 'status', 'warianty', 'id_promocji'];
    }

    public function filtersClass(): string
    {
        return PromotionExportQuery::class;
    }

    public function check(object $filters): void
    {
        // Every filter is checked by the validation of the class; none names a record.
    }

    public function describe(object $filters): array
    {
        $labels = null === $filters->status ? [] : ['Status: '.(self::STATUS_LABELS[$filters->status] ?? $filters->status)];
        if (null !== $filters->type) {
            $labels[] = 'Rodzaj: '.self::TYPE_LABELS[$filters->type];
        }
        $name = $filters->list()->namePart();
        if (null !== $name) {
            $labels[] = 'Szukaj: '.$name;
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        $page = $this->handle(new ExportPromotions(
            null === $filters->status ? null : PromotionStatus::from($filters->status),
            $startedAt,
            $cursor,
            $limit,
            $filters->type,
            $filters->list()->namePart(),
        ));
        \assert($page instanceof PromotionExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(PromotionListItem $promotion): array
    {
        return [
            $promotion->name,
            'cart' === $promotion->terms->type ? 'Koszykowa' : 'Katalogowa',
            match ($promotion->terms->benefitKind) {
                'percent' => $promotion->terms->benefitValue.'%',
                'amount' => CsvFormat::amount($promotion->terms->benefitValue ?? 0).' zł',
                default => 'Darmowa dostawa',
            },
            $promotion->terms->categoryName ?? $promotion->terms->categoryId,
            null === $promotion->terms->minimumOrderGross ? null : CsvFormat::amount($promotion->terms->minimumOrderGross),
            CsvFormat::polishTime($promotion->startsAt),
            CsvFormat::polishTime($promotion->endsAt),
            self::STATUS_LABELS[$promotion->status->value],
            $promotion->variantCount,
            $promotion->id,
        ];
    }
}
