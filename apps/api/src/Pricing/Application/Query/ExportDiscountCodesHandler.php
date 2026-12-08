<?php

declare(strict_types=1);

namespace App\Pricing\Application\Query;

use App\Pricing\Application\Port\DiscountCodeReader;
use App\Pricing\Application\Port\ListedDiscountCode;
use App\Shared\Domain\CursorText;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportDiscountCodesHandler
{
    public function __construct(private DiscountCodeReader $codes)
    {
    }

    /**
     * The codes by id, a key that never changes, so a code revised while the export runs is exported once (E4). The prefix
     * is compared as the list compares it (ListDiscountCodesHandler::prefix()); the status filter and the status of each
     * item are taken at the start of the job. Only the codes created at or before it; one code more than the limit is read
     * to tell the end.
     *
     * @throws InvalidDiscountCodeCursor a cursor that is not of this export
     */
    public function __invoke(ExportDiscountCodes $query): DiscountCodeExportPage
    {
        $after = self::after($query->cursor);
        $prefix = null === $query->q ? null : ListDiscountCodesHandler::prefix($query->q);
        if (false === $prefix) {
            return new DiscountCodeExportPage([], $query->cursor ?? [], true);
        }

        $codes = $this->codes->exportPage($query->status, $prefix, $query->startedAt, $after, $query->limit + 1);
        $ended = \count($codes) <= $query->limit;
        $codes = \array_slice($codes, 0, $query->limit);
        $last = array_last($codes);

        return new DiscountCodeExportPage(
            array_map(static fn (ListedDiscountCode $code): DiscountCodeView => ListDiscountCodesHandler::item($code, $query->startedAt), $codes),
            null === $last ? ($query->cursor ?? []) : ['after' => $last->id],
            $ended,
        );
    }

    /**
     * @param array<string, mixed>|null $cursor
     *
     * @throws InvalidDiscountCodeCursor
     */
    private static function after(?array $cursor): ?string
    {
        if (null === $cursor || [] === $cursor) {
            return null;
        }
        $id = $cursor['after'] ?? null;

        return CursorText::isUuid($id) ? $id : throw new InvalidDiscountCodeCursor();
    }
}
