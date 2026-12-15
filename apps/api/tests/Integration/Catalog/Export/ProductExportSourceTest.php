<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\UI\Http\Export\ProductExportQuery;
use App\Catalog\UI\Http\Export\ProductExportSource;
use App\Shared\Infrastructure\Export\ExportFilterNotFound;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Tests\Support\Search\IndexesProducts;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The export of products (docs/features/csv-transfer/spec.md, I5, E5) on shop_test (rolled back after each test) and the
 * index of the tests: the rows of the product file, read from a snapshot of the index in pages. Each test has its own
 * categories, so the products other tests left in the index are outside its filter.
 */
final class ProductExportSourceTest extends KernelTestCase
{
    use IndexesProducts;

    private Connection $connection;
    private ProductExportSource $source;
    private string $root;
    private string $child;
    private string $extra;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new ProductExportSource($bus);

        $this->root = Uuid::v4()->toRfc4122();
        $this->child = Uuid::v4()->toRfc4122();
        $this->extra = Uuid::v4()->toRfc4122();
        $suffix = substr($this->root, 0, 8);
        $this->connection->executeStatement(
            'INSERT INTO catalog_category (id, name, slug, path, parent_id, position, version) VALUES
                (:root, :rootName, :rootSlug, :rootPath, NULL, 900, 1),
                (:child, \'Koszulki\', \'koszulki\', :childPath, :root, 0, 1),
                (:extra, \'Promocje\', :extraSlug, :extraPath, NULL, 901, 1)',
            [
                'root' => $this->root, 'rootName' => 'Odzież '.$suffix, 'rootSlug' => 'odziez-'.$suffix, 'rootPath' => '/'.$this->root.'/',
                'child' => $this->child, 'childPath' => '/'.$this->root.'/'.$this->child.'/',
                'extra' => $this->extra, 'extraSlug' => 'promocje-'.$suffix, 'extraPath' => '/'.$this->extra.'/',
            ],
        );
    }

    public function testTheHeaderIsThatOfTheProductImport(): void
    {
        $header = $this->source->header();

        self::assertCount(9 + 60 + 4 + 4, $header);
        self::assertSame(['kod_produktu', 'nazwa', 'marka', 'krotki_opis', 'opis', 'status', 'klasa_podatkowa', 'kategoria_glowna', 'kategorie_dodatkowe', 'parametr_1_nazwa', 'parametr_1_wartosc', 'parametr_2_nazwa'], \array_slice($header, 0, 12));
        self::assertSame(['parametr_30_nazwa', 'parametr_30_wartosc', 'os_1', 'wartosc_1', 'os_2', 'wartosc_2', 'sku', 'ean', 'id_produktu', 'id_wariantu'], array_values(\array_slice($header, -10)));
        self::assertSame('produkty', $this->source->fileName());
        self::assertSame('products', $this->source->type());
        self::assertSame(PermissionCatalog::CATALOG_PRODUCTS_EXPORT, $this->source->attribute());
    }

    public function testAProductIsARowPerVariantWithItsFieldsRepeatedAndOneWithoutVariantsIsOneRow(): void
    {
        $shirt = $this->insertProduct('Koszulka', $this->child, [
            'code' => 'KOSZ-1', 'brand' => 'Marka', 'short_description' => 'Krótki', 'description' => "Linia 1\nLinia 2", 'status' => 'published', 'tax_class' => 'standard',
            'parameters' => [['name' => 'Materiał', 'value' => 'Bawełna'], ['name' => 'Kraj', 'value' => 'Polska']],
            'axes' => ['Kolor', 'Rozmiar'],
        ], [$this->extra, $this->root]);
        $red = $this->insertVariant($shirt, 0, ['Czerwony', 'M'], 'KOSZ-1-RED-M', '5901234123457');
        $blue = $this->insertVariant($shirt, 1, ['Niebieski', 'L'], 'KOSZ-1-BLUE-L', null);
        $mug = $this->insertProduct('Kubek', $this->root, ['code' => null, 'status' => 'draft', 'tax_class' => 'reduced']);
        $this->indexProducts([$shirt, $mug]);

        $rows = $this->export(new ProductExportQuery(category: $this->root), 10);
        $header = $this->source->header();
        $byColumn = array_map(static fn (array $row): array => array_combine($header, $row), $rows);

        $ordered = [$shirt, $mug];
        sort($ordered);
        self::assertSame($shirt === $ordered[0] ? [$shirt, $shirt, $mug] : [$mug, $shirt, $shirt], array_column($byColumn, 'id_produktu'));
        $first = array_values(array_filter($byColumn, static fn (array $row): bool => $row['id_wariantu'] === $red))[0];
        self::assertSame([
            'kod_produktu' => 'KOSZ-1', 'nazwa' => 'Koszulka', 'marka' => 'Marka', 'krotki_opis' => 'Krótki', 'opis' => "Linia 1\nLinia 2",
            'status' => 'opublikowany', 'klasa_podatkowa' => 'standard', 'kategoria_glowna' => $this->slugOf($this->root).'/koszulki',
            'kategorie_dodatkowe' => implode('|', self::sorted([$this->slugOf($this->root), $this->slugOf($this->extra)])),
            'parametr_1_nazwa' => 'Materiał', 'parametr_1_wartosc' => 'Bawełna', 'parametr_2_nazwa' => 'Kraj', 'parametr_2_wartosc' => 'Polska', 'parametr_3_nazwa' => '',
        ], array_intersect_key($first, array_flip(['kod_produktu', 'nazwa', 'marka', 'krotki_opis', 'opis', 'status', 'klasa_podatkowa', 'kategoria_glowna', 'kategorie_dodatkowe', 'parametr_1_nazwa', 'parametr_1_wartosc', 'parametr_2_nazwa', 'parametr_2_wartosc', 'parametr_3_nazwa'])));
        self::assertSame(['os_1' => 'Kolor', 'wartosc_1' => 'Czerwony', 'os_2' => 'Rozmiar', 'wartosc_2' => 'M', 'sku' => 'KOSZ-1-RED-M', 'ean' => '5901234123457'], array_intersect_key($first, array_flip(['os_1', 'wartosc_1', 'os_2', 'wartosc_2', 'sku', 'ean'])));
        $second = array_values(array_filter($byColumn, static fn (array $row): bool => $row['id_wariantu'] === $blue))[0];
        self::assertSame(['Niebieski', 'L', 'KOSZ-1-BLUE-L', ''], [$second['wartosc_1'], $second['wartosc_2'], $second['sku'], $second['ean']]);
        self::assertSame(array_diff_key($first, array_flip(['wartosc_1', 'wartosc_2', 'sku', 'ean', 'id_wariantu'])), array_diff_key($second, array_flip(['wartosc_1', 'wartosc_2', 'sku', 'ean', 'id_wariantu'])), 'the fields of the product repeat');

        $withoutVariants = array_values(array_filter($byColumn, static fn (array $row): bool => $row['id_produktu'] === $mug))[0];
        self::assertSame(ProductCode::ofId(ProductId::fromString($mug))->value(), $withoutVariants['kod_produktu'], 'a product stored without a code has the code of its id');
        self::assertSame(['szkic', 'reduced', $this->slugOf($this->root), '', '', '', '', '', '', '', ''], [$withoutVariants['status'], $withoutVariants['klasa_podatkowa'], $withoutVariants['kategoria_glowna'], $withoutVariants['kategorie_dodatkowe'], $withoutVariants['os_1'], $withoutVariants['wartosc_1'], $withoutVariants['os_2'], $withoutVariants['wartosc_2'], $withoutVariants['sku'], $withoutVariants['ean'], $withoutVariants['id_wariantu']]);
    }

    public function testThePagesReadOneSnapshotInTheOrderOfTheIdWithoutTheProductsAddedAfterItAndWithAChangedOneOnce(): void
    {
        $ids = [];
        foreach (range(1, 5) as $number) {
            $ids[] = $this->insertProduct('Produkt '.$number, $this->root);
        }
        $this->indexProducts($ids);
        sort($ids);
        $filters = new ProductExportQuery(category: $this->root);

        $first = $this->source->page($filters, null, new \DateTimeImmutable(), 2);
        self::assertFalse($first->ended);
        $added = $this->insertProduct('Dodany', $this->root);
        $this->connection->executeStatement("UPDATE catalog_product SET name = 'Zmieniony', version = version + 1 WHERE id = ?", [$ids[4]]);
        $this->indexProducts([$added, $ids[4]]);

        $pages = [$first];
        $cursor = $first->cursor;
        do {
            $page = $this->source->page($filters, $cursor, new \DateTimeImmutable(), 2);
            $pages[] = $page;
            $cursor = $page->cursor;
        } while (!$page->ended && \count($pages) < 10);
        $this->source->close($cursor);

        self::assertSame($ids, array_merge(...array_map(static fn (ExportPage $page): array => array_map(static fn (array $row): mixed => $row[array_key_last($row) - 1], $page->rows), $pages)));
        self::assertSame('Zmieniony', $pages[2]->rows[0][1], 'the row of a changed product is read from the database by the page');
        self::assertGreaterThanOrEqual(3, \count($pages));
    }

    public function testTheFiltersOfTheListApply(): void
    {
        $draft = $this->insertProduct('Kajak', $this->child, ['status' => 'draft']);
        $published = $this->insertProduct('Wiosło', $this->child, ['status' => 'published']);
        $elsewhere = $this->insertProduct('Wiosło', $this->extra, ['status' => 'published']);
        $this->indexProducts([$draft, $published, $elsewhere]);

        self::assertSame([$published], array_column($this->export(new ProductExportQuery(category: $this->root, status: 'published', sort: '-updatedAt'), 10), 77 - 2));
        self::assertSame([$draft], array_column($this->export(new ProductExportQuery(q: 'Kaj', category: $this->root), 10), 77 - 2));
    }

    public function testAnUnknownCategoryIsNotFoundBeforeTheJob(): void
    {
        try {
            $this->source->check(new ProductExportQuery(category: Uuid::v4()->toRfc4122()));
            self::fail('An unknown category passed the check.');
        } catch (ExportFilterNotFound $e) {
            self::assertSame('Kategoria nie istnieje.', $e->polishMessage);
        }
        $this->source->check(new ProductExportQuery(category: $this->root));
    }

    public function testTheFiltersAreDescribedInPolish(): void
    {
        self::assertSame(
            ['Szukaj: kajak', 'Kategoria: Koszulki', 'Status: Opublikowany', 'Zdjęcia: Bez zdjęć'],
            $this->source->describe(new ProductExportQuery(q: ' kajak ', category: $this->child, status: 'published', sort: 'name', images: 'none')),
        );
        self::assertSame(['Status: Szkic'], $this->source->describe(new ProductExportQuery(status: 'draft')));
        self::assertSame(
            ['Dostępność: Niedostępne', 'Cena: 10,00 zł – 129,99 zł', 'Marka: Halny, Kross'],
            $this->source->describe(new ProductExportQuery(availability: 'unavailable', priceMin: '1000', priceMax: '12999', brand: "Halny\nKross\nHalny")),
        );
        self::assertSame(['Cena: od 5,00 zł'], $this->source->describe(new ProductExportQuery(priceMin: '500')));
        self::assertSame([], $this->source->describe(new ProductExportQuery()));
    }

    public function testTheOfferFiltersHaveTheRulesOfTheList(): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        \assert($validator instanceof ValidatorInterface);
        $paths = static function (ProductExportQuery $filters) use ($validator): array {
            $found = [];
            foreach ($validator->validate($filters) as $violation) {
                $found[] = $violation->getPropertyPath();
            }

            return $found;
        };

        self::assertSame([], $paths(new ProductExportQuery(availability: 'available', priceMin: '100', priceMax: '200', brand: "Halny\nKross")));
        self::assertSame(['availability'], $paths(new ProductExportQuery(availability: 'soon')));
        self::assertSame(['priceMin'], $paths(new ProductExportQuery(priceMin: '-1')));
        self::assertSame(['priceMin'], $paths(new ProductExportQuery(priceMin: '300', priceMax: '200')));
        self::assertSame(['brand'], $paths(new ProductExportQuery(brand: "Halny\n")));
        self::assertSame(['brand'], $paths(new ProductExportQuery(brand: implode("\n", array_map(strval(...), range(1, 21))))));
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function export(ProductExportQuery $filters, int $limit): array
    {
        $rows = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->source->page($filters, $cursor, new \DateTimeImmutable(), max(1, $limit));
            $rows = [...$rows, ...$page->rows];
            $cursor = $page->cursor;
        } while (!$page->ended && ++$pages < 20);
        $this->source->close($cursor);

        return $rows;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $additional
     */
    private function insertProduct(string $name, string $category, array $fields = [], array $additional = []): string
    {
        $id = Uuid::v4()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO catalog_product (id, code, name, brand, short_description, description, status, tax_class, primary_category_id, parameters, variant_axes, images, version, updated_at)
             VALUES (:id, :code, :name, :brand, :short, :description, :status, :tax, :category, CAST(:parameters AS jsonb), CAST(:axes AS jsonb), CAST(:images AS jsonb), 1, now())',
            [
                // A valid key: the index of the tests is shared with the listing of the store, which reads it.
                'images' => json_encode([['key' => 'originals/'.str_repeat('a', 64).'.jpg', 'alt' => 'a']], \JSON_THROW_ON_ERROR),
                'id' => $id, 'code' => \array_key_exists('code', $fields) ? $fields['code'] : 'C-'.substr($id, 0, 8), 'name' => $name,
                'brand' => $fields['brand'] ?? '', 'short' => $fields['short_description'] ?? '', 'description' => $fields['description'] ?? '',
                'status' => $fields['status'] ?? 'published', 'tax' => $fields['tax_class'] ?? 'standard', 'category' => $category,
                'parameters' => json_encode($fields['parameters'] ?? [], \JSON_THROW_ON_ERROR), 'axes' => json_encode($fields['axes'] ?? [], \JSON_THROW_ON_ERROR),
            ],
        );
        foreach ($additional as $categoryId) {
            $this->connection->executeStatement('INSERT INTO catalog_product_category (product_id, category_id) VALUES (?, ?)', [$id, $categoryId]);
        }

        return $id;
    }

    /**
     * @param list<string> $values
     */
    private function insertVariant(string $productId, int $position, array $values, string $sku, ?string $ean): string
    {
        $id = Uuid::v4()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO catalog_product_variant (id, product_id, position, option_values, sku, ean) VALUES (?, ?, ?, CAST(? AS jsonb), ?, ?)',
            [$id, $productId, $position, json_encode($values, \JSON_THROW_ON_ERROR), $sku, $ean],
        );

        return $id;
    }

    private function slugOf(string $categoryId): string
    {
        $slug = $this->connection->fetchOne('SELECT slug FROM catalog_category WHERE id = ?', [$categoryId]);
        \assert(\is_string($slug));

        return $slug;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
