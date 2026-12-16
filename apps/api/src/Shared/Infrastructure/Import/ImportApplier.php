<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Import;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The import of one type of the panel's data from a CSV file (docs/features/csv-transfer/spec.md, "Wymagania: import"):
 * a module registers it by implementing this interface (the tag comes from it), and Backoffice runs the job, batch by
 * batch, without knowing the module's tables. The applier knows its columns (I7, F5), what a unit of the file is (a
 * row, or the consecutive rows of one product), how to check units against the current data (I3) and how to apply
 * one with the module's command (I10, I11).
 */
#[AutoconfigureTag(self::TAG)]
interface ImportApplier
{
    public const string TAG = 'app.import_applier';

    /** The `type` of the job in the API, e.g. `prices`. */
    public function type(): string;

    /** The permission of PermissionCatalog the staff member needs, at the creation of the job and at every later request (U1, U3). */
    public function attribute(): string;

    /** The start of the name of the template and of the report of errors, in Polish, e.g. `ceny`. */
    public function fileName(): string;

    /**
     * @return list<string> the columns the file must have
     */
    public function required(): array;

    /**
     * @return list<string> the columns the file may have
     */
    public function optional(): array;

    /**
     * @return list<string> the columns of the export the import skips (F5)
     */
    public function descriptive(): array;

    /**
     * @return list<array{string, string}> the columns that come only together: a file with one of a pair and without
     *                                     the other is refused (I9)
     */
    public function pairs(): array;

    /**
     * @return list<list<string>> the template (I14): the header and the example rows
     */
    public function template(): array;

    /**
     * Consecutive rows with the same key form one unit (the rows of one product); null makes the row a unit of its own.
     *
     * @param array<string, string> $cells
     */
    public function unitKey(array $cells): ?string;

    /**
     * The keys of the unit that the file may hold only once (I12), read from its cells without a read of the data; a
     * key that cannot be read (an invalid SKU) is left out, its error comes from the check.
     *
     * @return list<ImportKey>
     */
    public function keys(ImportUnit $unit): array;

    /**
     * Checks units against the current data with the rules of the module's commands (I3), with as few reads as the
     * batch allows.
     *
     * @param list<ImportUnit> $units
     *
     * @return list<ImportCheck> in the order of the units
     */
    public function check(array $units): array;

    /**
     * Applies one unit by the module's command: reads the current data, checks the unit again (the data may have
     * changed since the validation), sends no command when nothing changes (I10). Runs in the transaction of the unit.
     *
     * @throws ImportUnitRejected  when the unit is not valid or a rule of the domain refuses it
     * @throws ImportUnitPostponed when the module cannot apply it for now; the batch comes back later from this unit
     */
    public function apply(ImportUnit $unit, ImportAuthor $author): ImportOutcome;
}
