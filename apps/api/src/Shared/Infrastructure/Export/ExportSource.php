<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Export;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The export of one grid of the panel as an asynchronous job (docs/features/csv-transfer/spec.md, "Wymagania: eksport"): a
 * module registers it by implementing this interface (the tag comes from it), and Backoffice runs the job, page by page,
 * without knowing the module's tables. The source knows its columns (E3), the filters of its grid (E1) and how to read the
 * records in batches under a stable key (E4, E5).
 *
 * @template F of object
 */
#[AutoconfigureTag(self::TAG)]
interface ExportSource
{
    public const string TAG = 'app.export_source';

    /** The `type` of the job in the API, e.g. `products`. */
    public function type(): string;

    /** The permission of PermissionCatalog the staff member needs, at the creation of the job and at every later request (U1, U3). */
    public function attribute(): string;

    /** The start of the downloaded file's name, in Polish, without the moment and the extension, e.g. `produkty`. */
    public function fileName(): string;

    /**
     * @return list<string> the names of the columns, in their order
     */
    public function header(): array;

    /**
     * The class of the filters: the grid's query of the export, whose constructor takes the filters by name (texts only)
     * and whose constraints are the rules and the Polish messages of the grid's list.
     *
     * @return class-string<F>
     */
    public function filtersClass(): string;

    /**
     * Checks what the validation of the class cannot (e.g. that the category exists), before the job is created.
     *
     * @param F $filters
     *
     * @throws ExportFilterNotFound when a filter names something that does not exist
     */
    public function check(object $filters): void;

    /**
     * The filters as the tab shows them: Polish labels and values, in a stable order.
     *
     * @param F $filters
     *
     * @return list<string> e.g. `Status: Opublikowany`
     */
    public function describe(object $filters): array;

    /**
     * Reads the records after the cursor: the first page (null cursor) opens the snapshot of the source, if it has one. A page
     * may hold fewer records than the limit without being the last; the source ended only when the page says so.
     *
     * @param F                         $filters
     * @param array<string, mixed>|null $cursor    the cursor of the previous page, as it was returned (JSON-safe)
     * @param \DateTimeImmutable        $startedAt the moment of the database when the job started: records created later
     *                                             are not exported (E4)
     * @param positive-int              $limit     the most records read; a record may give several rows
     *
     * @throws ExportSnapshotLost when the snapshot of the source is gone (an expired point in time, a rebuilt index)
     */
    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage;

    /**
     * Releases what the cursor holds (the point in time of the index). It never throws: a failure is logged.
     *
     * @param array<string, mixed> $cursor
     */
    public function close(array $cursor): void;
}
