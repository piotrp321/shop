<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Import;

use App\Catalog\Application\Command\ImportProduct;
use App\Catalog\Application\Command\ProductImport;
use App\Catalog\Application\Query\CheckProductImports;
use App\Catalog\Application\Query\GetCategoryIdsBySlugPaths;
use App\Catalog\Application\Query\GetProductExportRecords;
use App\Catalog\Application\Query\GetProductIdsByCodes;
use App\Catalog\Application\Query\ProductExportRecord;
use App\Catalog\Application\Search\SearchIndexRebuildRunning;
use App\Catalog\Domain\Product\DuplicateVariantValues;
use App\Catalog\Domain\Product\InvalidProductVariants;
use App\Catalog\Domain\Product\InvalidVariantAxes;
use App\Catalog\Domain\Product\InvalidVariantValues;
use App\Catalog\Domain\Product\ProductAlreadyExists;
use App\Catalog\Domain\Product\ProductCodeAlreadyTaken;
use App\Catalog\Domain\Product\ProductModifiedConcurrently;
use App\Catalog\Domain\Product\ProductNotFound;
use App\Catalog\Domain\Product\ProductNotPublishable;
use App\Catalog\Domain\Product\SkuAlreadyTaken;
use App\Catalog\Domain\Product\SkuRepeated;
use App\Catalog\Domain\Product\SkuUsedByAnotherProduct;
use App\Catalog\Domain\Product\SlugAlreadyTaken;
use App\Catalog\Domain\Product\SlugLocked;
use App\Catalog\Domain\Product\SlugRequired;
use App\Catalog\Domain\Product\UnknownCategory;
use App\Catalog\Domain\Product\VariantAlreadyExists;
use App\Catalog\Domain\Product\VariantIdentityLocked;
use App\Catalog\UI\Http\CreateProductRequest;
use App\Shared\Domain\Text;
use App\Shared\Infrastructure\Import\ImportApplier;
use App\Shared\Infrastructure\Import\ImportAuthor;
use App\Shared\Infrastructure\Import\ImportCheck;
use App\Shared\Infrastructure\Import\ImportKey;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnit;
use App\Shared\Infrastructure\Import\ImportUnitPostponed;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The CSV import of products (docs/features/csv-transfer/spec.md, I5, I6, I9, I10): the rows of one product are a unit.
 * The file is merged over the product its code names (a column the file lacks keeps the field, a variant the file lacks
 * stays), the whole target is checked by the rules of the product form of the panel (ValidProductWrite, the same
 * messages) and then by the rules of the aggregate (ProductImport: the validation runs them without a write). A new
 * product and its variants get ids derived from the job, the code and the SKU, so a repeated unit gives the same ids.
 */
final readonly class ProductImportApplier implements ImportApplier
{
    /** Attribute of ProductVoter (Infrastructure): the applier only knows its name. */
    private const string IMPORT_PRODUCTS = 'IMPORT_PRODUCTS';

    private const string NEW_PRODUCT_COLUMN = 'Nowy produkt wymaga kolumny %s.';
    private const string NEW_VARIANT_VALUES = 'Nowy wariant wymaga wartości osi wariantów (kolumny wartosc_1 i wartosc_2).';
    private const string AXES_LOCKED = 'Importem nie zmienisz osi wariantów istniejącego produktu. Zmień je w formularzu produktu.';
    private const string UNKNOWN_CATEGORY = 'Nie ma kategorii o ścieżce %s.';
    private const string VARIANTS_INVALID = 'Warianty produktu są nieprawidłowe. Popraw je w formularzu produktu.';
    private const string PRODUCT_GONE = 'Produkt nie istnieje.';

    public function __construct(
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private ValidatorInterface $validator,
    ) {
    }

    public function type(): string
    {
        return 'products';
    }

    public function attribute(): string
    {
        return self::IMPORT_PRODUCTS;
    }

    public function fileName(): string
    {
        return 'produkty';
    }

    public function required(): array
    {
        return [ProductImportRow::CODE, ProductImportRow::SKU];
    }

    public function optional(): array
    {
        return ProductImportRow::optionalColumns();
    }

    public function descriptive(): array
    {
        return ['id_produktu', 'id_wariantu'];
    }

    public function pairs(): array
    {
        return ProductImportRow::pairs();
    }

    public function template(): array
    {
        $optional = ProductImportRow::optionalColumns();
        $header = [ProductImportRow::CODE, ...\array_slice($optional, 0, -1), ProductImportRow::SKU, ProductImportRow::EAN];
        $example = array_fill_keys($header, '');
        $example = [
            ...$example,
            ProductImportRow::CODE => 'KOSZULKA-BASIC',
            ProductImportRow::NAME => 'Koszulka basic',
            ProductImportRow::BRAND => 'Hallen',
            ProductImportRow::STATUS => 'szkic',
            ProductImportRow::TAX_CLASS => 'standard',
            ProductImportRow::MAIN_CATEGORY => 'odziez/koszulki',
            ProductImportRow::parameterName(1) => 'Materiał',
            ProductImportRow::parameterValue(1) => 'Bawełna',
            ProductImportRow::axis(1) => 'Rozmiar',
            ProductImportRow::value(1) => 'M',
            ProductImportRow::SKU => 'KOSZULKA-BASIC-M',
        ];

        return [$header, array_values($example)];
    }

    public function unitKey(array $cells): string
    {
        return ProductImportRow::code($cells) ?? trim($cells[ProductImportRow::CODE] ?? '');
    }

    public function keys(ImportUnit $unit): array
    {
        $keys = [];
        $first = $unit->firstRow();
        $code = ProductImportRow::code($unit->rows[$first]);
        if (null !== $code) {
            $keys[] = new ImportKey('product:'.$code, $first, ProductImportRow::CODE, $code);
        }
        foreach ($unit->rows as $number => $cells) {
            $sku = ProductImportRow::sku($cells);
            if (null !== $sku) {
                $keys[] = new ImportKey('sku:'.$sku, $number, ProductImportRow::SKU, $sku);
            }
        }

        return $keys;
    }

    public function check(array $units): array
    {
        $prepared = $this->prepare($units, null);
        $commands = array_values(array_filter(array_map(static fn (array $unit): ?ImportProduct => $unit['command'], $prepared)));
        $results = [] === $commands ? [] : $this->ask(new CheckProductImports($commands));
        \assert(\is_array($results));

        $checks = [];
        foreach ($prepared as $unit) {
            if (null === $unit['command']) {
                \assert([] !== $unit['errors']);
                $checks[] = ImportCheck::invalid($unit['errors']);

                continue;
            }
            $result = array_shift($results);
            $checks[] = \is_string($result)
                ? ImportCheck::valid(self::outcome($result))
                : ImportCheck::invalid(self::refusal($result instanceof \Throwable ? $result : new \LogicException(), $unit)[0]);
        }

        return $checks;
    }

    public function apply(ImportUnit $unit, ImportAuthor $author): ImportOutcome
    {
        [$prepared] = $this->prepare([$unit], $author);
        if (null === $prepared['command']) {
            \assert([] !== $prepared['errors']);

            throw new ImportUnitRejected($prepared['errors']);
        }
        try {
            // command.bus unwraps the exception of its handler.
            $result = $this->commandBus->dispatch($prepared['command'])->last(HandledStamp::class)?->getResult();
        } catch (SearchIndexRebuildRunning $rebuild) {
            throw new ImportUnitPostponed($rebuild);
        } catch (\DomainException $refused) {
            [$errors, $retryable] = self::refusal($refused, $prepared);

            throw new ImportUnitRejected($errors, $retryable, $refused);
        }
        \assert(\is_string($result));

        return self::outcome($result);
    }

    /**
     * The commands of the units, with as few reads as the batch allows: the products of the codes, their current data
     * and the categories of the paths, each in one query.
     *
     * @param list<ImportUnit>  $units
     * @param ImportAuthor|null $author the job and its author, for the ids of new products and variants; null for a validation
     *
     * @return list<array{command: ImportProduct|null, errors: list<ImportRowError>, firstRow: int, variantRows: list<int>}>
     */
    private function prepare(array $units, ?ImportAuthor $author): array
    {
        $reads = array_map(ProductImportRow::read(...), $units);
        $codes = array_values(array_unique(array_filter(array_map(static fn (ProductImportRow $read): ?string => $read->code, $reads))));
        $ids = [];
        foreach (array_chunk($codes, GetProductIdsByCodes::MAX_CODES) as $chunk) {
            $ids = [...$ids, ...$this->askMap(new GetProductIdsByCodes($chunk))];
        }
        $records = [];
        foreach (array_chunk(array_values($ids), GetProductExportRecords::MAX_IDS) as $chunk) {
            foreach ($this->askArray(new GetProductExportRecords($chunk)) as $record) {
                \assert($record instanceof ProductExportRecord);
                $records[$record->id] = $record;
            }
        }

        $targets = [];
        $paths = [];
        foreach ($reads as $read) {
            $id = null === $read->code ? null : ($ids[$read->code] ?? null);
            $target = self::merge($read, null === $id ? null : ($records[$id] ?? null));
            $targets[] = $target;
            $paths = [...$paths, $target['mainCategory'], ...$target['additionalCategories']];
        }
        $paths = array_values(array_unique(array_filter($paths, static fn (string $path): bool => '' !== $path)));
        $categories = [] === $paths ? [] : $this->askMap(new GetCategoryIdsBySlugPaths($paths));

        $prepared = [];
        foreach ($reads as $index => $read) {
            $prepared[] = $this->command($read, $targets[$index], $categories, null === $read->code ? null : ($ids[$read->code] ?? null), $author);
        }

        return $prepared;
    }

    /**
     * The file over the current product (I9), or over the defaults of a new one.
     *
     * @return array{
     *     errors: list<ImportRowError>, fields: array<string, string>, status: 'draft'|'published', mainCategory: string, additionalCategories: list<string>,
     *     parameters: list<array{name: string, value: string}>, parameterNumbers: list<int>, axes: list<string>, axisNumbers: list<int>,
     *     variants: list<array{id: string|null, values: list<string>, sku: string, ean: string, row: int|null}>, version: int|null, missingColumns: list<string>
     * }
     */
    private static function merge(ProductImportRow $read, ?ProductExportRecord $record): array
    {
        $errors = $read->errors;
        $first = $read->firstRow;
        $missing = [];
        if (null === $record) {
            foreach ([ProductImportRow::NAME => $read->fields[ProductImportRow::NAME] ?? null, ProductImportRow::TAX_CLASS => $read->fields[ProductImportRow::TAX_CLASS] ?? null, ProductImportRow::MAIN_CATEGORY => $read->mainCategory] as $column => $value) {
                if (null === $value && null !== $read->code) {
                    $errors[] = new ImportRowError($first, '', \sprintf(self::NEW_PRODUCT_COLUMN, $column));
                    $missing[] = $column;
                }
            }
        }
        $current = [
            ProductImportRow::SLUG => $record->slug ?? '',
            ProductImportRow::NAME => $record->name ?? '',
            ProductImportRow::BRAND => $record->brand ?? '',
            ProductImportRow::SHORT_DESCRIPTION => $record->shortDescription ?? '',
            ProductImportRow::DESCRIPTION => $record->description ?? '',
            ProductImportRow::TAX_CLASS => $record->taxClass ?? '',
        ];
        $fields = [...$current, ...$read->fields];

        if (null !== $read->parameters) {
            $parameters = array_map(static fn (array $parameter): array => ['name' => $parameter['name'], 'value' => $parameter['value']], $read->parameters);
            $parameterNumbers = array_map(static fn (array $parameter): int => $parameter['number'], $read->parameters);
        } else {
            $parameters = array_map(static fn ($parameter): array => ['name' => $parameter->name, 'value' => $parameter->value], $record->parameters ?? []);
            $parameterNumbers = array_map(static fn (int $index): int => $index + 1, array_keys($parameters));
        }

        $axes = array_map(static fn (array $axis): string => $axis['name'], $read->axes ?? []);
        $axisNumbers = array_map(static fn (array $axis): int => $axis['number'], $read->axes ?? []);
        $variants = [];
        $bySku = [];
        if (null !== $record) {
            if (null !== $read->axes && array_map(Text::normalize(...), $axes) !== $record->variantAxes) {
                $errors[] = new ImportRowError($first, ProductImportRow::axis(1), self::AXES_LOCKED);
            }
            if (null === $read->axes) {
                $axisNumbers = array_map(static fn (int $index): int => $index + 1, array_keys($record->variantAxes));
            }
            $axes = $record->variantAxes;
            foreach ($record->variants as $variant) {
                if ('' !== $variant->sku) {
                    $bySku[$variant->sku] = \count($variants);
                }
                $variants[] = ['id' => $variant->id, 'values' => $variant->optionValues, 'sku' => $variant->sku, 'ean' => $variant->ean, 'row' => null];
            }
        }
        // A variant without SKU is not changed by the import (D2); a new product needs the SKU of each variant.
        if (null === $record) {
            foreach ($read->rowsWithoutSku as $row) {
                $errors[] = new ImportRowError($row, ProductImportRow::SKU, ProductImportRow::SKU_REQUIRED);
            }
        }
        foreach ($read->variants as $row) {
            $known = $bySku[$row['sku']] ?? null;
            if (null !== $known) {
                $variants[$known] = [
                    ...$variants[$known],
                    'values' => $row['values'] ?? $variants[$known]['values'],
                    'ean' => $row['ean'] ?? $variants[$known]['ean'],
                    'row' => $row['row'],
                ];

                continue;
            }
            if ([] !== $axes && null === $row['values']) {
                $errors[] = new ImportRowError($row['row'], '', self::NEW_VARIANT_VALUES);
            }
            $bySku[$row['sku']] = \count($variants);
            $variants[] = ['id' => null, 'values' => $row['values'] ?? [], 'sku' => $row['sku'], 'ean' => $row['ean'] ?? '', 'row' => $row['row']];
        }

        return [
            'errors' => $errors,
            'fields' => $fields,
            'status' => $read->status ?? (null === $record ? 'draft' : ('published' === $record->status ? 'published' : 'draft')),
            'mainCategory' => $read->mainCategory ?? $record->mainCategory ?? '',
            'additionalCategories' => $read->additionalCategories ?? $record->additionalCategories ?? [],
            'parameters' => $parameters,
            'parameterNumbers' => $parameterNumbers,
            'axes' => $axes,
            'axisNumbers' => $axisNumbers,
            'variants' => $variants,
            'version' => $record?->version,
            'missingColumns' => $missing,
        ];
    }

    /**
     * The target checked by the rules of the product form (ValidProductWrite), its violations at the cells of the file.
     *
     * @param array{
     *     errors: list<ImportRowError>, fields: array<string, string>, status: 'draft'|'published', mainCategory: string, additionalCategories: list<string>,
     *     parameters: list<array{name: string, value: string}>, parameterNumbers: list<int>, axes: list<string>, axisNumbers: list<int>,
     *     variants: list<array{id: string|null, values: list<string>, sku: string, ean: string, row: int|null}>, version: int|null, missingColumns: list<string>
     * } $target
     * @param array<string, string> $categories the category id by path
     *
     * @return array{command: ImportProduct|null, errors: list<ImportRowError>, firstRow: int, variantRows: list<int>}
     */
    private function command(ProductImportRow $read, array $target, array $categories, ?string $productId, ?ImportAuthor $author): array
    {
        $first = $read->firstRow;
        $errors = $target['errors'];
        $variantRows = array_map(static fn (array $variant): int => $variant['row'] ?? $first, $target['variants']);

        $mainCategoryId = $categories[$target['mainCategory']] ?? null;
        if (null === $mainCategoryId && '' !== $target['mainCategory']) {
            $errors[] = new ImportRowError($first, ProductImportRow::MAIN_CATEGORY, \sprintf(self::UNKNOWN_CATEGORY, $target['mainCategory']));
        }
        $additionalCategoryIds = [];
        foreach ($target['additionalCategories'] as $path) {
            $id = $categories[$path] ?? null;
            if (null === $id) {
                $errors[] = new ImportRowError($first, ProductImportRow::ADDITIONAL_CATEGORIES, \sprintf(self::UNKNOWN_CATEGORY, $path));
            }
            // An unknown path is reported above; a distinct id stands for it, so the form reports nothing more there.
            $additionalCategoryIds[] = $id ?? Uuid::v4()->toRfc4122();
        }

        $body = new CreateProductRequest(
            name: $target['fields'][ProductImportRow::NAME],
            slug: $target['fields'][ProductImportRow::SLUG],
            shortDescription: $target['fields'][ProductImportRow::SHORT_DESCRIPTION],
            brand: $target['fields'][ProductImportRow::BRAND],
            description: $target['fields'][ProductImportRow::DESCRIPTION],
            parameters: $target['parameters'],
            mainCategoryId: $mainCategoryId ?? ('' === $target['mainCategory'] ? null : Uuid::v4()->toRfc4122()),
            additionalCategoryIds: $additionalCategoryIds,
            taxClass: $target['fields'][ProductImportRow::TAX_CLASS],
            images: [],
            variantAxes: $target['axes'],
            variants: array_map(static fn (array $variant): array => ['variantId' => null, 'values' => $variant['values'], 'sku' => $variant['sku'], 'ean' => $variant['ean']], $target['variants']),
            code: $read->code,
        );
        // An empty main category and a column a new product lacks are reported by the row; the form would say it again.
        foreach ($this->validator->validate($body) as $violation) {
            $path = $violation->getPropertyPath();
            if ('mainCategoryId' === $path && '' === $target['mainCategory']) {
                continue;
            }
            [$row, $column] = self::cell($path, $first, $variantRows, $target['parameterNumbers'], $target['axisNumbers']);
            if (\in_array($column, $target['missingColumns'], true)) {
                continue;
            }
            $errors[] = new ImportRowError($row, $column, (string) $violation->getMessage());
        }

        if ([] !== $errors || null === $read->code || null === $mainCategoryId) {
            \assert([] !== $errors);

            return ['command' => null, 'errors' => self::sorted($errors), 'firstRow' => $first, 'variantRows' => $variantRows];
        }

        $namespace = null === $author ? null : Uuid::fromString($author->importId);
        $newId = static fn (string $name): string => null === $namespace ? Uuid::v7()->toRfc4122() : Uuid::v5($namespace, $name)->toRfc4122();

        return [
            'command' => new ImportProduct(
                $productId ?? $newId('product:'.$read->code),
                null !== $productId,
                $read->code,
                $target['fields'][ProductImportRow::NAME],
                $target['fields'][ProductImportRow::SLUG],
                $target['fields'][ProductImportRow::SHORT_DESCRIPTION],
                $target['fields'][ProductImportRow::BRAND],
                $target['fields'][ProductImportRow::DESCRIPTION],
                $target['parameters'],
                $mainCategoryId,
                $additionalCategoryIds,
                $target['fields'][ProductImportRow::TAX_CLASS],
                $target['status'],
                $target['axes'],
                array_map(static fn (array $variant): array => [
                    'id' => $variant['id'] ?? $newId('variant:'.$read->code.':'.$variant['sku']),
                    'values' => $variant['values'],
                    'sku' => $variant['sku'],
                    'ean' => $variant['ean'],
                ], $target['variants']),
                $author?->staffId,
                $target['version'],
            ),
            'errors' => [],
            'firstRow' => $first,
            'variantRows' => $variantRows,
        ];
    }

    /**
     * The cell of the file a violation of the product form points to.
     *
     * @param list<int> $variantRows      the row of each variant of the target
     * @param list<int> $parameterNumbers the N of each parameter of the target
     * @param list<int> $axisNumbers      the N of each axis of the target
     *
     * @return array{int, string}
     */
    private static function cell(string $path, int $first, array $variantRows, array $parameterNumbers, array $axisNumbers): array
    {
        $simple = [
            'name' => ProductImportRow::NAME, 'slug' => ProductImportRow::SLUG, 'shortDescription' => ProductImportRow::SHORT_DESCRIPTION,
            'brand' => ProductImportRow::BRAND, 'description' => ProductImportRow::DESCRIPTION, 'taxClass' => ProductImportRow::TAX_CLASS,
            'mainCategoryId' => ProductImportRow::MAIN_CATEGORY, 'code' => ProductImportRow::CODE,
        ];
        if (isset($simple[$path])) {
            return [$first, $simple[$path]];
        }
        if (str_starts_with($path, 'additionalCategoryIds')) {
            return [$first, ProductImportRow::ADDITIONAL_CATEGORIES];
        }
        if (1 === preg_match('/^parameters\[(\d+)\](?:\.(name|value))?$/', $path, $match)) {
            $number = $parameterNumbers[(int) $match[1]] ?? 1;

            return [$first, 'value' === ($match[2] ?? '') ? ProductImportRow::parameterValue($number) : ProductImportRow::parameterName($number)];
        }
        if (str_starts_with($path, 'parameters')) {
            return [$first, ProductImportRow::parameterName(1)];
        }
        if (1 === preg_match('/^variantAxes\[(\d+)\]/', $path, $match)) {
            return [$first, ProductImportRow::axis($axisNumbers[(int) $match[1]] ?? 1)];
        }
        if (str_starts_with($path, 'variantAxes')) {
            return [$first, ProductImportRow::axis(1)];
        }
        if (1 === preg_match('/^variants\[(\d+)\](?:\.(values|sku|ean))?(?:\[(\d+)\])?/', $path, $match)) {
            $row = $variantRows[(int) $match[1]] ?? $first;

            return match ($match[2] ?? '') {
                'values' => [$row, ProductImportRow::value(isset($match[3]) ? ($axisNumbers[(int) $match[3]] ?? 1) : ($axisNumbers[0] ?? 1))],
                'ean' => [$row, ProductImportRow::EAN],
                default => [$row, ProductImportRow::SKU],
            };
        }

        return [$first, str_starts_with($path, 'variants') ? ProductImportRow::SKU : ''];
    }

    /**
     * What a rule of the domain that refuses the product means for the report, and whether a new read may help (I10).
     *
     * @param array{firstRow: int, variantRows: list<int>} $unit
     *
     * @return array{non-empty-list<ImportRowError>, bool}
     */
    private static function refusal(\Throwable $refused, array $unit): array
    {
        $first = $unit['firstRow'];
        $variantRow = static fn (int $index): int => $unit['variantRows'][$index] ?? $first;
        $error = match (true) {
            $refused instanceof SlugLocked, $refused instanceof SlugAlreadyTaken, $refused instanceof SlugRequired => new ImportRowError($first, ProductImportRow::SLUG, $refused->getMessage()),
            $refused instanceof ProductCodeAlreadyTaken => new ImportRowError($first, ProductImportRow::CODE, $refused->getMessage()),
            $refused instanceof UnknownCategory => new ImportRowError($first, null === $refused->index ? ProductImportRow::MAIN_CATEGORY : ProductImportRow::ADDITIONAL_CATEGORIES, $refused->getMessage()),
            $refused instanceof SkuRepeated, $refused instanceof SkuUsedByAnotherProduct => new ImportRowError($variantRow($refused->index), ProductImportRow::SKU, $refused->getMessage()),
            $refused instanceof SkuAlreadyTaken => new ImportRowError($first, ProductImportRow::SKU, $refused->getMessage()),
            $refused instanceof ProductNotPublishable => new ImportRowError($first, ProductImportRow::STATUS, $refused->getMessage()),
            $refused instanceof InvalidVariantAxes, $refused instanceof InvalidVariantValues, $refused instanceof InvalidProductVariants, $refused instanceof DuplicateVariantValues => new ImportRowError($first, '', self::VARIANTS_INVALID),
            $refused instanceof ProductNotFound => new ImportRowError($first, '', self::PRODUCT_GONE),
            $refused instanceof VariantIdentityLocked, $refused instanceof ProductModifiedConcurrently, $refused instanceof ProductAlreadyExists, $refused instanceof VariantAlreadyExists => new ImportRowError($first, '', $refused->getMessage()),
            default => throw new \LogicException('An unexpected refusal of a product import.', previous: $refused),
        };

        // Another writer of the same product (or of its code, SKU or ids) since the read: a new read decides.
        return [[$error], $refused instanceof ProductModifiedConcurrently || $refused instanceof ProductCodeAlreadyTaken || $refused instanceof SkuAlreadyTaken
            || $refused instanceof ProductAlreadyExists || $refused instanceof VariantAlreadyExists];
    }

    private static function outcome(string $result): ImportOutcome
    {
        return match ($result) {
            ProductImport::CREATED => ImportOutcome::Created,
            ProductImport::CHANGED => ImportOutcome::Changed,
            default => ImportOutcome::Unchanged,
        };
    }

    /**
     * @param non-empty-list<ImportRowError> $errors
     *
     * @return non-empty-list<ImportRowError> by row
     */
    private static function sorted(array $errors): array
    {
        usort($errors, static fn (ImportRowError $a, ImportRowError $b): int => $a->row <=> $b->row);

        return $errors;
    }

    private function ask(object $query): mixed
    {
        return $this->queryBus->dispatch($query)->last(HandledStamp::class)?->getResult();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function askArray(object $query): array
    {
        $result = $this->ask($query);
        \assert(\is_array($result));

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function askMap(object $query): array
    {
        $map = [];
        foreach ($this->askArray($query) as $key => $value) {
            \assert(\is_string($value));
            $map[(string) $key] = $value;
        }

        return $map;
    }
}
