<?php

declare(strict_types=1);

namespace App\Tests\Support\Import;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Shared\Infrastructure\Import\ImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportCheck;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitRejected;

/**
 * An import of the tests (registered by the autoconfiguration of tests/Support in the `test` environment): the column
 * `n` holds a number, which the file may hold only once; `0` changes nothing, a number above 100 is invalid. Rows with
 * the same optional `grupa` in a row form one unit. The units applied are recorded; a test makes chosen numbers fail.
 */
final class NumbersImportApplier implements ImportApplier
{
    public const string TYPE = 'test-numbers';

    /** @var list<list<string>> the numbers of the units applied, in order */
    public static array $applied = [];
    /** @var list<int> the number of units checked by each call of check() */
    public static array $checks = [];
    /** @var array<int|string, \Throwable> the number whose unit throws once when applied */
    public static array $failOnce = [];
    /** @var array<int|string, ImportOutcome> the number whose unit the apply finds with another outcome than the validation (data changed in between) */
    public static array $outcomeAtApply = [];

    public static function reset(): void
    {
        self::$applied = [];
        self::$checks = [];
        self::$failOnce = [];
        self::$outcomeAtApply = [];
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function attribute(): string
    {
        return PermissionCatalog::PRICING_PRICES_IMPORT;
    }

    public function fileName(): string
    {
        return 'liczby';
    }

    public function required(): array
    {
        return ['n'];
    }

    public function optional(): array
    {
        return ['grupa'];
    }

    public function descriptive(): array
    {
        return [];
    }

    public function pairs(): array
    {
        return [];
    }

    public function template(): array
    {
        return [['n'], ['1']];
    }

    public function unitKey(array $cells): ?string
    {
        $group = $cells['grupa'] ?? '';

        return '' === $group ? null : $group;
    }

    public function keys(ImportUnit $unit): array
    {
        $keys = [];
        foreach ($unit->rows as $row => $cells) {
            $keys[] = new ImportKey('n:'.$cells['n'], $row, 'n', $cells['n']);
        }

        return $keys;
    }

    public function check(array $units): array
    {
        self::$checks[] = \count($units);

        return array_map(static function (ImportUnit $unit): ImportCheck {
            $errors = self::errors($unit);

            return [] === $errors ? ImportCheck::valid(self::outcome($unit)) : ImportCheck::invalid($errors);
        }, $units);
    }

    public function apply(ImportUnit $unit, ImportAuthor $author): ImportOutcome
    {
        $errors = self::errors($unit);
        if ([] !== $errors) {
            throw new ImportUnitRejected($errors);
        }
        $numbers = array_values(array_map(static fn (array $cells): string => $cells['n'], $unit->rows));
        foreach ($numbers as $number) {
            if (isset(self::$failOnce[$number])) {
                $failure = self::$failOnce[$number];
                unset(self::$failOnce[$number]);
                throw $failure;
            }
        }
        self::$applied[] = $numbers;

        return self::$outcomeAtApply[$numbers[0]] ?? self::outcome($unit);
    }

    /**
     * @return list<ImportRowError>
     */
    private static function errors(ImportUnit $unit): array
    {
        $errors = [];
        foreach ($unit->rows as $row => $cells) {
            if (!ctype_digit($cells['n']) || (int) $cells['n'] > 100) {
                $errors[] = new ImportRowError($row, 'n', 'Liczba musi wynosić od 0 do 100.');
            }
        }

        return $errors;
    }

    private static function outcome(ImportUnit $unit): ImportOutcome
    {
        foreach ($unit->rows as $cells) {
            if ('0' !== $cells['n']) {
                return ImportOutcome::Changed;
            }
        }

        return ImportOutcome::Unchanged;
    }
}
