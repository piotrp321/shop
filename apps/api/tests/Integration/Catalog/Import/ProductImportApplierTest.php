<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Import;

use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\UI\Http\Export\ProductExportQuery;
use App\Catalog\UI\Http\Export\ProductExportSource;
use App\Shared\Infrastructure\Import\ImportOutcome;
use App\Shared\Infrastructure\Import\ImportRowError;
use App\Shared\Infrastructure\Import\ImportUnitRejected;
use App\Tests\Support\Search\IndexesProducts;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The import of products (docs/features/csv-transfer/spec.md, I5, I6, I10) on shop_test: the validation of units and
 * their execution by ImportProduct, with the same errors.
 */
final class ProductImportApplierTest extends KernelTestCase
{
    use IndexesProducts;
    use ProductImportFixtures;

    protected function setUp(): void
    {
        $this->setUpImport();
    }

    public function testTheFileOfTheExportImportedBackChangesNothing(): void
    {
        $shirt = $this->createProduct('KOSZ-1', ['Kolor', 'Rozmiar'], [['values' => ['Czarny', 'M'], 'sku' => 'KOSZ-1-M'], ['values' => ['Czarny', 'L'], 'sku' => 'KOSZ-1-L']], ProductStatus::Published, [['name' => 'Materiał', 'value' => 'Bawełna']], 'Hallen', [$this->extra, $this->first]);
        $mug = $this->createProduct('KUBEK-1', variants: [['values' => [], 'sku' => 'KUBEK-1-1']]);
        $this->connection->executeStatement('UPDATE catalog_product_variant SET sku = NULL WHERE sku = ?', ['KUBEK-1-1']);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof \Doctrine\ORM\EntityManagerInterface);
        $entityManager->clear();
        $this->indexProducts([$shirt, $mug]);
        $queryBus = self::getContainer()->get('query.bus');
        \assert($queryBus instanceof MessageBusInterface);
        $source = new ProductExportSource($queryBus);
        $page = $source->page(new ProductExportQuery(category: $this->root), null, new \DateTimeImmutable(), 10);
        $source->close($page->cursor);
        $header = $source->header();
        $rows = array_map(static fn (array $row): array => array_diff_key(array_combine($header, array_map(static fn (mixed $cell): string => (string) $cell, $row)), array_flip(['id_produktu', 'id_wariantu'])), $page->rows);
        $units = array_values(array_map(self::unit(...), self::byCode($rows)));
        $versions = [$this->product($shirt)['version'], $this->product($mug)['version']];

        $checks = $this->applier->check($units);
        $outcomes = array_map(fn ($unit): ImportOutcome => $this->applier->apply($unit, self::author()), $units);

        self::assertSame([[], []], array_map(static fn ($check): array => $check->errors, $checks));
        self::assertSame([ImportOutcome::Unchanged, ImportOutcome::Unchanged], array_map(static fn ($check): ?ImportOutcome => $check->outcome, $checks));
        self::assertSame([ImportOutcome::Unchanged, ImportOutcome::Unchanged], $outcomes);
        self::assertSame($versions, [$this->product($shirt)['version'], $this->product($mug)['version']]);
        self::assertSame(0, $this->changes($shirt) + $this->changes($mug));
    }

    public function testTheValidationOfABatchReadsAsMuchForTwentyUnitsAsForOne(): void
    {
        $units = [];
        for ($i = 0; $i < 21; ++$i) {
            $code = 'PARTIA-'.$i;
            $this->createProduct($code, ['Rozmiar'], [['values' => ['M'], 'sku' => $code.'-M'], ['values' => ['L'], 'sku' => $code.'-L']], additionalCategories: [$this->extra]);
            $units[] = self::unit(array_map(fn (string $size): array => [
                'kod_produktu' => $code, 'sku' => $code.'-'.$size, 'nazwa' => 'Nowa '.$code, 'kategoria_glowna' => $this->childPath,
                'kategorie_dodatkowe' => $this->extraPath, 'os_1' => 'Rozmiar', 'wartosc_1' => $size,
            ], ['M', 'L']));
        }
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof \Doctrine\ORM\EntityManagerInterface);
        $counter = self::getContainer()->get(\App\Tests\Support\StatementCounter::class);
        \assert($counter instanceof \App\Tests\Support\StatementCounter);
        $entityManager->clear();
        $this->applier->check([$units[20]]);

        $statements = [];
        foreach ([1, 20] as $number) {
            $entityManager->clear();
            $before = $counter->executions();
            $checks = $this->applier->check(\array_slice($units, 0, $number));
            $statements[$number] = $counter->executions() - $before;

            self::assertSame(array_fill(0, $number, [ImportOutcome::Changed, []]), array_map(static fn ($check): array => [$check->outcome, $check->errors], $checks));
        }

        self::assertSame($statements[1], $statements[20], 'the reads of the units are shared by the batch');
    }

    public function testTheTemplateIsOneProductWithTwoVariantsInACategoryOfTheDemoAndPassesTheValidation(): void
    {
        $template = $this->applier->template();
        $header = $template[0];
        $examples = \array_slice($template, 1);
        $rows = array_map(static fn (array $row): array => array_combine($header, $row), $examples);

        self::assertCount(2, $rows);
        self::assertSame(['M', 'L'], array_column($rows, 'wartosc_1'));
        self::assertSame(['Materiał', 'Krój'], [$rows[0]['parametr_1_nazwa'], $rows[0]['parametr_2_nazwa']]);
        $catalog = Yaml::parseFile(\dirname(__DIR__, 4).'/fixtures/catalog.yaml');
        self::assertIsArray($catalog);
        self::assertContains($rows[0]['kategoria_glowna'], self::paths(self::list($catalog['categories'] ?? null)), 'make seed has the category of the template');

        // In the category tree of the test, which has no categories of the demo.
        $unit = self::unit(array_map(fn (array $row): array => [...$row, 'kategoria_glowna' => $this->childPath], $rows));
        $check = $this->applier->check([$unit])[0];
        self::assertSame([], $check->errors);
        self::assertSame(ImportOutcome::Created, $check->outcome);
    }

    public function testAnUnknownCodeCreatesADraftWithItsVariantsAndTheSameJobGivesTheSameIds(): void
    {
        $unit = self::unit([
            self::fullRow(['kod_produktu' => 'nowy-1', 'nazwa' => 'Nowy produkt', 'status' => 'szkic', 'klasa_podatkowa' => 'standard', 'kategoria_glowna' => $this->childPath, 'kategorie_dodatkowe' => $this->extraPath, 'os_1' => 'Rozmiar', 'wartosc_1' => 'M', 'sku' => 'NOWY-1-M']),
            self::fullRow(['kod_produktu' => 'NOWY-1', 'nazwa' => 'Nowy produkt', 'status' => 'szkic', 'klasa_podatkowa' => 'standard', 'kategoria_glowna' => $this->childPath, 'kategorie_dodatkowe' => $this->extraPath, 'os_1' => 'Rozmiar', 'wartosc_1' => 'L', 'sku' => 'NOWY-1-L', 'ean' => '5901234123457']),
        ]);

        self::assertSame(ImportOutcome::Created, $this->applier->check([$unit])[0]->outcome);
        $author = self::author();
        self::assertSame(ImportOutcome::Created, $this->applier->apply($unit, $author));

        $id = $this->productIdOfCode('NOWY-1');
        self::assertNotNull($id);
        $product = $this->product($id);
        self::assertSame(['Nowy produkt', 'draft', $this->child], [$product['name'], $product['status'], $product['primary_category_id']]);
        self::assertIsInt($product['public_id'], 'the database numbers the new product');
        self::assertSame([['sku' => 'NOWY-1-M', 'values' => '["M"]'], ['sku' => 'NOWY-1-L', 'values' => '["L"]']], $this->variants($id));
        self::assertSame(\App\Catalog\Domain\Product\ProductId::fromString((string) \Symfony\Component\Uid\Uuid::v5(\Symfony\Component\Uid\Uuid::fromString($author->importId), 'product:NOWY-1'))->toString(), $id);
    }

    public function testAChangeIsOneWriteWithOneEventAndAPublicationFollowsTheRuleOfImages(): void
    {
        $id = $this->createProduct('KOSZ-2');
        $unit = self::unit([['kod_produktu' => 'KOSZ-2', 'sku' => 'KOSZ-2-1', 'nazwa' => 'Nowa nazwa', 'status' => 'opublikowany']]);

        $check = $this->applier->check([$unit])[0];

        self::assertEquals([new ImportRowError(2, 'status', 'Dodaj co najmniej jedno zdjęcie przed publikacją.')], $check->errors);

        $edit = self::unit([['kod_produktu' => 'KOSZ-2', 'sku' => 'KOSZ-2-1', 'nazwa' => 'Nowa nazwa', 'marka' => 'Hallen']]);
        $version = $this->product($id)['version'];
        \assert(\is_int($version));
        self::assertSame(ImportOutcome::Changed, $this->applier->apply($edit, self::author()));
        self::assertSame(['Nowa nazwa', 'Hallen', $version + 1], [$this->product($id)['name'], $this->product($id)['brand'], $this->product($id)['version']]);
        self::assertSame(1, $this->changes($id));
    }

    public function testAnUnknownSkuAddsAVariantAndTheVariantsTheFileLacksStay(): void
    {
        $id = $this->createProduct('KOSZ-3', ['Rozmiar'], [['values' => ['M'], 'sku' => 'KOSZ-3-M'], ['values' => ['L'], 'sku' => 'KOSZ-3-L']]);
        $unit = self::unit([['kod_produktu' => 'KOSZ-3', 'os_1' => 'Rozmiar', 'wartosc_1' => 'XL', 'sku' => 'KOSZ-3-XL'], ['kod_produktu' => 'KOSZ-3', 'os_1' => 'Rozmiar', 'wartosc_1' => 'S', 'sku' => 'kosz-3-m']]);

        self::assertSame(ImportOutcome::Changed, $this->applier->apply($unit, self::author()));

        self::assertSame([['sku' => 'KOSZ-3-M', 'values' => '["S"]'], ['sku' => 'KOSZ-3-L', 'values' => '["L"]'], ['sku' => 'KOSZ-3-XL', 'values' => '["XL"]']], $this->variants($id));
    }

    public function testTheValidationFindsTheProductOfTheCodeZero(): void
    {
        $this->createProduct('0', ['Rozmiar'], [['values' => ['M'], 'sku' => 'ZERO-M']]);

        $checks = $this->applier->check([
            self::unit([['kod_produktu' => '0', 'os_1' => 'Rozmiar', 'wartosc_1' => 'M', 'sku' => 'ZERO-M', 'nazwa' => 'Zero nowe']]),
        ]);

        self::assertSame([], $checks[0]->errors);
        self::assertSame(ImportOutcome::Changed, $checks[0]->outcome);
    }

    public function testTheValidationRefusesASkuOfDigitsOfAnotherProductAndKeepsItForItsOwner(): void
    {
        $this->createProduct('CYFRY', ['Rozmiar'], [['values' => ['M'], 'sku' => '1234567']]);
        $this->createProduct('KOSZ-6', ['Rozmiar'], [['values' => ['M'], 'sku' => 'KOSZ-6-M']]);

        $checks = $this->applier->check([
            self::unit([['kod_produktu' => 'KOSZ-6', 'os_1' => 'Rozmiar', 'wartosc_1' => 'L', 'sku' => '1234567']]),
            self::unit([['kod_produktu' => 'CYFRY', 'os_1' => 'Rozmiar', 'wartosc_1' => 'M', 'sku' => '1234567', 'nazwa' => 'Cyfry nowe']]),
        ]);

        self::assertEquals([new ImportRowError(2, 'sku', 'Kod SKU jest już używany przez inny produkt.')], $checks[0]->errors);
        self::assertSame([], $checks[1]->errors);
    }

    public function testTheRulesOfTheProductAreErrorsAtTheCellsOfTheFile(): void
    {
        $this->createProduct('INNY-1');
        $this->createProduct('KOSZ-4', ['Rozmiar'], [['values' => ['M'], 'sku' => 'KOSZ-4-M']]);
        $units = [
            // A SKU of another product.
            self::unit([['kod_produktu' => 'KOSZ-4', 'os_1' => 'Rozmiar', 'wartosc_1' => 'L', 'sku' => 'INNY-1-1']]),
            // Another axis of an existing product.
            self::unit([['kod_produktu' => 'KOSZ-4', 'os_1' => 'Kolor', 'wartosc_1' => 'M', 'sku' => 'KOSZ-4-M']]),
            // A text of the form's rules and an unknown category.
            self::unit([['kod_produktu' => 'KOSZ-4', 'sku' => 'KOSZ-4-M', 'nazwa' => '', 'kategoria_glowna' => 'nie/ma']]),
            // A new product without a column it needs.
            self::unit([['kod_produktu' => 'NOWY-2', 'sku' => 'NOWY-2-1', 'nazwa' => 'Nowy']]),
            // A new product with a row without SKU.
            self::unit([
                ['kod_produktu' => 'NOWY-3', 'sku' => 'NOWY-3-1', 'nazwa' => 'Nowy', 'klasa_podatkowa' => 'standard', 'kategoria_glowna' => $this->childPath],
                ['kod_produktu' => 'NOWY-3', 'sku' => '', 'nazwa' => 'Nowy', 'klasa_podatkowa' => 'standard', 'kategoria_glowna' => $this->childPath],
            ]),
        ];

        $checks = $this->applier->check($units);

        self::assertEquals([new ImportRowError(2, 'sku', 'Kod SKU jest już używany przez inny produkt.')], $checks[0]->errors);
        self::assertEquals([new ImportRowError(2, 'os_1', 'Importem nie zmienisz osi wariantów istniejącego produktu. Zmień je w formularzu produktu.')], $checks[1]->errors);
        self::assertEquals([new ImportRowError(2, 'kategoria_glowna', 'Nie ma kategorii o ścieżce nie/ma.'), new ImportRowError(2, 'nazwa', 'Podaj nazwę produktu.')], $checks[2]->errors);
        self::assertEquals([new ImportRowError(2, '', 'Nowy produkt wymaga kolumny klasa_podatkowa.'), new ImportRowError(2, '', 'Nowy produkt wymaga kolumny kategoria_glowna.')], $checks[3]->errors);
        self::assertEquals([new ImportRowError(3, 'sku', 'SKU jest wymagane.')], $checks[4]->errors);

        try {
            $this->applier->apply($units[0], self::author());
            self::fail('Expected ImportUnitRejected.');
        } catch (ImportUnitRejected $rejected) {
            self::assertEquals($checks[0]->errors, $rejected->errors, 'the execution reports what the validation did');
            self::assertFalse($rejected->retryable);
        }
    }

    /**
     * @param list<mixed> $categories the tree of fixtures/catalog.yaml
     *
     * @return list<string> the paths of slugs
     */
    private static function paths(array $categories, string $prefix = ''): array
    {
        $paths = [];
        foreach ($categories as $category) {
            self::assertIsArray($category);
            self::assertIsString($category['slug'] ?? null);
            $path = $prefix.$category['slug'];
            $paths = [...$paths, $path, ...self::paths(self::list($category['children'] ?? []), $path.'/')];
        }

        return $paths;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsList($value);

        return $value;
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return array<string, non-empty-list<array<string, string>>>
     */
    private static function byCode(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['kod_produktu']][] = $row;
        }

        return $groups;
    }
}
