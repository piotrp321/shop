<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Import;

use App\Shared\Infrastructure\Import\ImportOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The partial import (docs/features/csv-transfer/spec.md, I9): a column the file lacks keeps the field, an empty cell
 * clears an optional field and is an error of a required one, the parameters are a group.
 */
final class PartialImportTest extends KernelTestCase
{
    use ProductImportFixtures;

    protected function setUp(): void
    {
        $this->setUpImport();
    }

    /**
     * @param array<string, string> $cells    the cells besides the code and the SKU
     * @param array<string, mixed>  $expected the columns of catalog_product after the import
     */
    #[DataProvider('cases')]
    public function testTheCellsOfTheFile(array $cells, array $expected): void
    {
        $id = $this->createProduct('CZESC-1', [], [], parameters: [['name' => 'Materiał', 'value' => 'Bawełna'], ['name' => 'Kraj', 'value' => 'Polska']], brand: 'Hallen');

        $this->applier->apply(self::unit([['kod_produktu' => 'CZESC-1', 'sku' => 'CZESC-1-1', ...$cells]]), self::author());

        $product = $this->product($id);
        foreach ($expected as $column => $value) {
            self::assertSame($value, 'parameters' === $column ? json_decode(self::text($product[$column]), true) : $product[$column], $column);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        yield 'no column keeps the field' => [['nazwa' => 'Inna nazwa'], ['name' => 'Inna nazwa', 'brand' => 'Hallen']];
        yield 'an empty optional cell clears it' => [['marka' => ''], ['brand' => '', 'name' => 'Produkt CZESC-1']];
        yield 'spaces at the ends are trimmed' => [['marka' => '  Nowa  '], ['brand' => 'Nowa']];
        yield 'the parameters are the non-empty pairs of the file' => [
            ['parametr_1_nazwa' => '', 'parametr_1_wartosc' => '', 'parametr_2_nazwa' => 'Waga', 'parametr_2_wartosc' => '2 kg'],
            ['parameters' => [['name' => 'Waga', 'value' => '2 kg']]],
        ];
        yield 'no parameter columns keep the parameters' => [['opis' => 'Opis'], ['parameters' => [['name' => 'Materiał', 'value' => 'Bawełna'], ['name' => 'Kraj', 'value' => 'Polska']]]];
    }

    public function testAnEmptyRequiredCellIsAnError(): void
    {
        $this->createProduct('CZESC-2');

        $check = $this->applier->check([self::unit([['kod_produktu' => 'CZESC-2', 'sku' => 'CZESC-2-1', 'klasa_podatkowa' => '']])])[0];

        self::assertNull($check->outcome);
        self::assertSame(['klasa_podatkowa'], array_map(static fn ($error): string => $error->column, $check->errors));
    }

    public function testTheSameValuesAreNoChange(): void
    {
        $id = $this->createProduct('CZESC-3', brand: 'Hallen');
        $version = $this->product($id)['version'];

        self::assertSame(ImportOutcome::Unchanged, $this->applier->apply(self::unit([['kod_produktu' => 'czesc-3', 'sku' => 'CZESC-3-1', 'marka' => ' Hallen ', 'status' => 'szkic']]), self::author()));
        self::assertSame($version, $this->product($id)['version']);
    }

    private static function text(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}
