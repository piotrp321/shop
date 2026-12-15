<?php

declare(strict_types=1);

namespace App\Review\UI\Http\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Review\Application\Port\ProductLabels;
use App\Review\Application\Query\ExportReviews;
use App\Review\Application\Query\ReviewExportPage;
use App\Review\Application\View\BackofficeReviewView;
use App\Review\Domain\ReviewStatus;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the list of the reviews (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per review with the
 * status filter of the list, read from the database by id, newest first ({@see ExportReviews}); only the reviews first
 * written at or before the start of the job (E4). No snapshot: every page is its own short read. Who moderates the
 * reviews exports them.
 *
 * @implements ExportSource<ReviewExportQuery>
 */
final class ReviewExportSource implements ExportSource
{
    use HandleTrait;

    /** The names in the panel (apps/admin/src/reviews/format.ts). */
    private const array STATUS_LABELS = ['pending' => 'Do moderacji', 'approved' => 'Opublikowana', 'rejected' => 'Odrzucona'];
    private const array FILTER_LABELS = ['pending' => 'Do moderacji', 'approved' => 'Opublikowane', 'rejected' => 'Odrzucone'];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus, private readonly ProductLabels $labels)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'reviews';
    }

    public function attribute(): string
    {
        return PermissionCatalog::CATALOG_REVIEWS_MODERATE;
    }

    public function fileName(): string
    {
        return 'opinie';
    }

    public function header(): array
    {
        return ['produkt', 'ocena', 'tresc', 'autor', 'status', 'napisana', 'id_produktu', 'id_opinii'];
    }

    public function filtersClass(): string
    {
        return ReviewExportQuery::class;
    }

    public function check(object $filters): void
    {
        // The status is checked by the validation of the class; it names no record.
    }

    public function describe(object $filters): array
    {
        $labels = \is_string($filters->status) ? ['Status: '.(self::FILTER_LABELS[$filters->status] ?? $filters->status)] : [];
        $product = $filters->product();
        if (null !== $product) {
            // A product Catalog no longer has matches nothing; the tab still names the filter.
            $labels[] = 'Produkt: '.($this->labels->of([$product], thumbnails: false)[$product]->name ?? 'usunięty');
        }

        return $labels;
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only the values of the list.
        $page = $this->handle(new ExportReviews(\is_string($filters->status) ? ReviewStatus::from($filters->status) : null, $startedAt, $cursor, $limit, $filters->product()));
        \assert($page instanceof ReviewExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(BackofficeReviewView $view): array
    {
        $review = $view->review;

        return [
            $view->product?->name,
            $review->rating,
            $review->body,
            $review->authorName,
            self::STATUS_LABELS[$review->status] ?? $review->status,
            CsvFormat::polishTime($review->submittedAt),
            $review->productId,
            $review->id,
        ];
    }
}
