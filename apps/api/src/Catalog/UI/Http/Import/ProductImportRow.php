<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Import;

use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\VariantAxes;
use App\Shared\Domain\CodeText;
use App\Shared\Domain\Text;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;

/**
 * The rows of one product of a CSV import (docs/features/csv-transfer/spec.md, I5, I9) as the import needs them, read
 * without the data: a column the file lacks is null (the field stays), a cell is taken as written (the rules of texts
 * come with the validation of the product). The fields of the product come from its first row; another row with a
 * different one is an error of that row (I5), and so of the whole product.
 */
final readonly class ProductImportRow
{
    public const string CODE = 'kod_produktu';
    public const string SLUG = 'slug';
    public const string NAME = 'nazwa';
    public const string BRAND = 'marka';
    public const string SHORT_DESCRIPTION = 'krotki_opis';
    public const string DESCRIPTION = 'opis';
    public const string STATUS = 'status';
    public const string TAX_CLASS = 'klasa_podatkowa';
    public const string MAIN_CATEGORY = 'kategoria_glowna';
    public const string ADDITIONAL_CATEGORIES = 'kategorie_dodatkowe';
    public const string SKU = 'sku';
    public const string EAN = 'ean';

    /** The texts of the product: a column the file has replaces the field. */
    public const array TEXT_FIELDS = [self::SLUG, self::NAME, self::BRAND, self::SHORT_DESCRIPTION, self::DESCRIPTION, self::TAX_CLASS];

    private const array STATUSES = ['szkic' => 'draft', 'opublikowany' => 'published'];

    private const string CODE_REQUIRED = 'Kod produktu jest wymagany.';
    private const string CODE_INVALID = 'Kod produktu może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.';
    public const string SKU_REQUIRED = 'SKU jest wymagane.';
    private const string SKU_INVALID = 'SKU może mieć od 1 do 40 znaków: litery A–Z, cyfry oraz znaki - _ . / i musi zaczynać się literą albo cyfrą.';
    private const string STATUS_REQUIRED = 'Status jest wymagany.';
    private const string STATUS_INVALID = 'Status musi mieć wartość szkic albo opublikowany.';
    private const string MAIN_CATEGORY_REQUIRED = 'Kategoria główna jest wymagana.';
    private const string DIFFERENT = 'Pole produktu różni się od wiersza %d tego produktu. Wiersze jednego produktu mają te same pola produktu.';
    private const string VALUE_WITHOUT_AXIS = 'Wartość wariantu wymaga nazwy osi w kolumnie %s.';

    /**
     * @param array<string, string>                                                           $fields               the TEXT_FIELDS the file has, by column
     * @param 'draft'|'published'|null                                                        $status
     * @param list<string>|null                                                               $additionalCategories the slug paths
     * @param list<array{name: string, value: string, number: int}>|null                      $parameters           the non-empty pairs, with their N
     * @param list<array{name: string, number: int}>|null                                     $axes                 the named axes, with their N
     * @param list<array{row: int, sku: string, values: list<string>|null, ean: string|null}> $variants             the rows with a valid SKU
     * @param list<int>                                                                       $rowsWithoutSku       the rows with an empty SKU (D2: the variant is not changed)
     * @param list<ImportRowError>                                                            $errors
     */
    private function __construct(
        public int $firstRow,
        public ?string $code,
        public array $fields,
        public ?string $status,
        public ?string $mainCategory,
        public ?array $additionalCategories,
        public ?array $parameters,
        public ?array $axes,
        public array $variants,
        public array $rowsWithoutSku,
        public array $errors,
    ) {
    }

    /**
     * @return list<string> the columns of the format of products (I5) other than the code and the SKU, in its order
     */
    public static function optionalColumns(): array
    {
        $parameters = [];
        foreach (range(1, ProductParameters::MAX_PARAMETERS) as $number) {
            $parameters[] = self::parameterName($number);
            $parameters[] = self::parameterValue($number);
        }
        $axes = [];
        foreach (range(1, VariantAxes::MAX_AXES) as $number) {
            $axes[] = self::axis($number);
            $axes[] = self::value($number);
        }

        return [
            self::SLUG, self::NAME, self::BRAND, self::SHORT_DESCRIPTION, self::DESCRIPTION, self::STATUS, self::TAX_CLASS, self::MAIN_CATEGORY, self::ADDITIONAL_CATEGORIES,
            ...$parameters, ...$axes, self::EAN,
        ];
    }

    /**
     * @return list<array{string, string}> the columns that come only together (I9)
     */
    public static function pairs(): array
    {
        $pairs = [];
        foreach (range(1, ProductParameters::MAX_PARAMETERS) as $number) {
            $pairs[] = [self::parameterName($number), self::parameterValue($number)];
        }
        foreach (range(1, VariantAxes::MAX_AXES) as $number) {
            $pairs[] = [self::axis($number), self::value($number)];
        }

        return $pairs;
    }

    public static function parameterName(int $number): string
    {
        return 'parametr_'.$number.'_nazwa';
    }

    public static function parameterValue(int $number): string
    {
        return 'parametr_'.$number.'_wartosc';
    }

    public static function axis(int $number): string
    {
        return 'os_'.$number;
    }

    public static function value(int $number): string
    {
        return 'wartosc_'.$number;
    }

    /**
     * The code of the product of a row by the rule of CodeText, null for an empty or invalid one.
     *
     * @param array<string, string> $cells
     */
    public static function code(array $cells): ?string
    {
        try {
            return CodeText::optional($cells[self::CODE] ?? '', 'ProductCode');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The SKU of a row by the rule of CodeText, null for an empty or invalid one.
     *
     * @param array<string, string> $cells
     */
    public static function sku(array $cells): ?string
    {
        try {
            return CodeText::optional($cells[self::SKU] ?? '', 'Sku');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public static function read(ImportUnit $unit): self
    {
        $first = $unit->firstRow();
        $cells = $unit->rows[$first];
        $errors = [];

        foreach (self::productColumns($cells) as $column) {
            foreach ($unit->rows as $number => $row) {
                if ($number !== $first && ($row[$column] ?? '') !== $cells[$column]) {
                    $errors[] = new ImportRowError($number, $column, \sprintf(self::DIFFERENT, $first));
                }
            }
        }

        $code = null;
        try {
            $code = CodeText::optional($cells[self::CODE] ?? '', 'ProductCode');
            if (null === $code) {
                $errors[] = new ImportRowError($first, self::CODE, self::CODE_REQUIRED);
            }
        } catch (\InvalidArgumentException) {
            $errors[] = new ImportRowError($first, self::CODE, self::CODE_INVALID);
        }

        $fields = [];
        foreach (self::TEXT_FIELDS as $column) {
            if (\array_key_exists($column, $cells)) {
                $fields[$column] = $cells[$column];
            }
        }

        $status = null;
        if (\array_key_exists(self::STATUS, $cells)) {
            $text = mb_strtolower(Text::normalize($cells[self::STATUS]));
            $status = self::STATUSES[$text] ?? null;
            if (null === $status) {
                $errors[] = new ImportRowError($first, self::STATUS, '' === $text ? self::STATUS_REQUIRED : self::STATUS_INVALID);
            }
        }

        $mainCategory = null;
        if (\array_key_exists(self::MAIN_CATEGORY, $cells)) {
            $mainCategory = self::path($cells[self::MAIN_CATEGORY]);
            if ('' === $mainCategory) {
                $errors[] = new ImportRowError($first, self::MAIN_CATEGORY, self::MAIN_CATEGORY_REQUIRED);
            }
        }
        $additionalCategories = null;
        if (\array_key_exists(self::ADDITIONAL_CATEGORIES, $cells)) {
            $additionalCategories = array_values(array_filter(array_map(self::path(...), explode('|', $cells[self::ADDITIONAL_CATEGORIES])), static fn (string $path): bool => '' !== $path));
        }

        $parameters = null;
        foreach (range(1, ProductParameters::MAX_PARAMETERS) as $number) {
            if (!\array_key_exists(self::parameterName($number), $cells)) {
                continue;
            }
            $parameters ??= [];
            $name = $cells[self::parameterName($number)];
            $value = $cells[self::parameterValue($number)] ?? '';
            if ('' !== Text::normalize($name) || '' !== Text::normalize($value)) {
                $parameters[] = ['name' => $name, 'value' => $value, 'number' => $number];
            }
        }

        $axes = null;
        foreach (range(1, VariantAxes::MAX_AXES) as $number) {
            if (!\array_key_exists(self::axis($number), $cells)) {
                continue;
            }
            $axes ??= [];
            if ('' !== Text::normalize($cells[self::axis($number)])) {
                $axes[] = ['name' => $cells[self::axis($number)], 'number' => $number];
            }
        }

        $variants = [];
        $withoutSku = [];
        foreach ($unit->rows as $number => $row) {
            $values = null;
            if (null !== $axes) {
                $values = [];
                foreach (range(1, VariantAxes::MAX_AXES) as $axisNumber) {
                    $value = $row[self::value($axisNumber)] ?? '';
                    if ('' !== Text::normalize($cells[self::axis($axisNumber)] ?? '')) {
                        $values[] = $value;
                    } elseif ('' !== Text::normalize($value)) {
                        $errors[] = new ImportRowError($number, self::value($axisNumber), \sprintf(self::VALUE_WITHOUT_AXIS, self::axis($axisNumber)));
                    }
                }
            }
            try {
                $sku = CodeText::optional($row[self::SKU] ?? '', 'Sku');
            } catch (\InvalidArgumentException) {
                $errors[] = new ImportRowError($number, self::SKU, self::SKU_INVALID);

                continue;
            }
            if (null === $sku) {
                $withoutSku[] = $number;

                continue;
            }
            $variants[] = ['row' => $number, 'sku' => $sku, 'values' => $values, 'ean' => \array_key_exists(self::EAN, $row) ? $row[self::EAN] : null];
        }

        return new self($first, $code, $fields, $status, $mainCategory, $additionalCategories, $parameters, $axes, $variants, $withoutSku, $errors);
    }

    /**
     * @param array<string, string> $cells
     *
     * @return list<string> the columns of the product (not of a variant) the file has
     */
    private static function productColumns(array $cells): array
    {
        $variantColumns = [self::CODE, self::SKU, self::EAN];
        foreach (range(1, VariantAxes::MAX_AXES) as $number) {
            $variantColumns[] = self::value($number);
        }

        return array_values(array_filter(array_keys($cells), static fn (string $column): bool => !\in_array($column, $variantColumns, true)));
    }

    /** A slug path as the export writes it: the spaces and slashes at its ends are not part of it. */
    private static function path(string $text): string
    {
        return trim(Text::normalize($text), '/');
    }
}
