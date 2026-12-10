<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Demo;

use App\Catalog\Application\Address\ProductSlug;
use App\Catalog\Application\Demo\DemoCatalog;
use App\Catalog\Application\Demo\DemoProduct;
use App\Catalog\Domain\Product\Ean;
use App\Catalog\Domain\Product\ProductBrand;
use App\Catalog\Domain\Product\ProductDescription;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\Sku;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Demo\DemoCatalogDefinition;
use App\Catalog\Infrastructure\Demo\DemoCatalogExpander;
use App\Catalog\Infrastructure\Demo\YamlDemoCatalogSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the real definition (apps/api/fixtures/catalog.yaml) against edits that break the demo data.
 */
final class RealDemoCatalogTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../../../fixtures';

    private static DemoCatalog $catalog;

    public static function setUpBeforeClass(): void
    {
        self::$catalog = new DemoCatalogExpander()->expand(DemoCatalogDefinition::fromFile(self::FIXTURES.'/catalog.yaml'), self::FIXTURES.'/images');
    }

    public function testProductIsABrandTimesModelWithAboutOneThousandVariants(): void
    {
        self::assertCount(191, self::$catalog->products);

        $variants = array_sum(array_map(static fn (DemoProduct $product): int => \count($product->variants), self::$catalog->products));
        self::assertGreaterThanOrEqual(1000, $variants);
        self::assertLessThanOrEqual(1200, $variants);
        foreach (self::$catalog->products as $product) {
            self::assertLessThanOrEqual(21, \count($product->variants), $product->name);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, list<list<string>>}> the product type, the axes and the values of each axis
     */
    public static function axesOfTypes(): iterable
    {
        $shoeSizes = ['40', '41', '42', '43', '44', '45', '46'];
        $clothesSizes = ['S', 'M', 'L', 'XL'];
        $helmetSizes = ['S', 'M', 'L'];

        yield 'road shoes' => ['Buty szosowe', ['Kolor', 'Rozmiar'], [['czarny', 'niebieski'], $shoeSizes]];
        yield 'trail shoes' => ['Buty trailowe', ['Kolor', 'Rozmiar'], [['czarny', 'zielony', 'pomarańczowy'], $shoeSizes]];
        yield 'football boots' => ['Buty piłkarskie', ['Kolor', 'Rozmiar'], [['czarny', 'niebieski'], $shoeSizes]];
        yield 'running jacket' => ['Kurtka biegowa', ['Kolor', 'Rozmiar'], [['czarny', 'granatowy', 'limonkowy'], $clothesSizes]];
        yield 'running shirt' => ['Koszulka biegowa', ['Kolor', 'Rozmiar'], [['biały', 'szary', 'turkusowy'], $clothesSizes]];
        yield 'ski jacket' => ['Kurtka narciarska', ['Kolor', 'Rozmiar'], [['czerwony', 'granatowy', 'czarny'], $clothesSizes]];
        yield 'wetsuit' => ['Pianka pływacka', ['Kolor', 'Rozmiar'], [['czarny', 'grafitowy'], $clothesSizes]];
        yield 'mountain bike' => ['Rower górski', ['Kolor', 'Rozmiar ramy'], [['grafitowy', 'zielony', 'pomarańczowy'], $helmetSizes]];
        yield 'electric bike' => ['Rower elektryczny', ['Kolor', 'Rozmiar ramy'], [['czarny', 'grafitowy', 'niebieski'], $helmetSizes]];
        yield 'bike helmet' => ['Kask rowerowy', ['Kolor', 'Rozmiar'], [['czarny', 'biały', 'czerwony'], $helmetSizes]];
        yield 'multisport helmet' => ['Kask wielosportowy', ['Kolor', 'Rozmiar'], [['czarny', 'biały', 'niebieski'], $helmetSizes]];
        yield 'downhill skis' => ['Narty zjazdowe', ['Kolor', 'Długość'], [['grafitowy', 'czerwony'], ['160 cm', '170 cm', '180 cm']]];
        yield 'touring skis' => ['Narty skiturowe', ['Kolor', 'Długość'], [['niebieski', 'pomarańczowy'], ['164 cm', '172 cm', '180 cm']]];
        yield 'guide' => ['Przewodnik', ['Oprawa'], [['oprawa miękka', 'oprawa twarda']]];
        yield 'map' => ['Mapa turystyczna', ['Wersja'], [['składana', 'laminowana']]];
        yield 'freeze-dried meal' => ['Danie liofilizowane', ['Porcja'], [['jednoosobowa', 'dwuosobowa']]];
        yield 'energy bar' => ['Baton energetyczny', ['Smak'], [['czekoladowy', 'orzechowy', 'owocowy']]];
        yield 'energy gel' => ['Żel energetyczny', ['Smak'], [['cytrynowy', 'malinowy', 'pomarańczowy']]];
        yield 'protein powder' => ['Odżywka białkowa', ['Smak'], [['czekoladowa', 'waniliowa', 'truskawkowa']]];
        yield 'electrolytes' => ['Elektrolity w tabletkach', ['Smak'], [['cytrynowe', 'pomarańczowe']]];
        yield 'adjustable dumbbells' => ['Hantle regulowane', [], []];
        yield 'running backpack' => ['Plecak biegowy', ['Kolor'], [['czarny', 'pomarańczowy']]];
        yield 'kayak' => ['Kajak turystyczny', ['Kolor'], [['pomarańczowy', 'zielony']]];
        yield 'volleyball' => ['Piłka siatkowa', ['Kolor'], [['biało-niebieski', 'żółto-niebieski']]];
    }

    /**
     * @param list<string>       $axes
     * @param list<list<string>> $axisValues
     */
    #[DataProvider('axesOfTypes')]
    public function testProductTypeHasItsAxesAndTheProductOfTheirValuesInFileOrder(string $type, array $axes, array $axisValues): void
    {
        $group = array_values(array_filter(self::$catalog->products, static fn (DemoProduct $product): bool => str_starts_with($product->name, $type.' ')));
        self::assertNotSame([], $group, $type);

        $expected = [[]];
        foreach ($axisValues as $values) {
            $expected = array_merge(...array_map(static fn (array $combination): array => array_map(static fn (string $value): array => [...$combination, $value], $values), $expected));
        }
        foreach ($group as $product) {
            self::assertSame($axes, $product->variantAxes, $product->name);
            self::assertSame($expected, array_column($product->variants, 'values'), $product->name);
        }
    }

    public function testEveryOtherProductTypeVariesByColourOnly(): void
    {
        $typed = [];
        foreach (self::axesOfTypes() as [$type]) {
            $typed[] = $type.' ';
        }

        $others = array_filter(
            self::$catalog->products,
            static fn (DemoProduct $product): bool => [] === array_filter($typed, static fn (string $prefix): bool => str_starts_with($product->name, $prefix)),
        );
        self::assertNotSame([], $others);
        foreach ($others as $product) {
            self::assertSame(['Kolor'], $product->variantAxes, $product->name);
            self::assertGreaterThanOrEqual(2, \count($product->variants), $product->name);
            self::assertLessThanOrEqual(3, \count($product->variants), $product->name);
        }
    }

    public function testEveryColourHasTheOneFormThatAgreesWithTheAxisSoTheFacetHasOneValuePerColour(): void
    {
        foreach (self::$catalog->products as $product) {
            $axis = array_search('Kolor', $product->variantAxes, true);
            if (false === $axis) {
                continue;
            }
            foreach ($product->variants as $variant) {
                self::assertMatchesRegularExpression('/[yi]$/u', $variant['values'][$axis], $product->name.': „czarny”, not „czarne” or „czarna”');
            }
        }
    }

    public function testNeitherNameNorSlugHoldsAVariantValue(): void
    {
        foreach (self::$catalog->products as $product) {
            foreach ($product->variants as $variant) {
                foreach ($variant['values'] as $value) {
                    // Sizes such as "S" or "40" are too short and too common to look for in a text.
                    if (mb_strlen($value) < 4) {
                        continue;
                    }
                    self::assertStringNotContainsString(mb_strtolower($value), mb_strtolower($product->name), $product->name);
                    self::assertStringNotContainsString(ProductSlug::of($value), ProductSlug::of($product->name), $product->name);
                }
            }
        }
    }

    public function testSomeProductsHaveTheDefaultVariantOnly(): void
    {
        $dumbbells = array_filter(self::$catalog->products, static fn (DemoProduct $product): bool => str_starts_with($product->name, 'Hantle regulowane '));

        self::assertCount(4, $dumbbells);
        foreach ($dumbbells as $product) {
            self::assertSame([], $product->variantAxes);
            self::assertCount(1, $product->variants);
            self::assertSame([], $product->variants[0]['values']);
        }
    }

    public function testEveryTopLevelBranchIsThreeToFourLevelsDeep(): void
    {
        $depthByRoot = [];
        foreach (self::$catalog->categories as $category) {
            $root = explode('/', $category->slugPath)[0];
            $depthByRoot[$root] = max($depthByRoot[$root] ?? 0, substr_count($category->slugPath, '/') + 1);
        }

        self::assertCount(7, $depthByRoot);
        foreach ($depthByRoot as $root => $depth) {
            self::assertGreaterThanOrEqual(3, $depth, $root);
            self::assertLessThanOrEqual(4, $depth, $root);
        }
    }

    public function testSourceAcceptsTheRealDefinitionAndPhotos(): void
    {
        $catalog = new YamlDemoCatalogSource(self::FIXTURES.'/catalog.yaml', self::FIXTURES.'/images')->load();

        self::assertCount(\count(self::$catalog->products), $catalog->products);
    }

    public function testEveryImageFileExists(): void
    {
        $files = [];
        foreach (self::$catalog->products as $product) {
            foreach ($product->images as $image) {
                $files[$image['file']] = true;
            }
        }

        self::assertNotSame([], $files);
        foreach (array_keys($files) as $file) {
            self::assertFileExists(self::FIXTURES.'/images/'.$file);
        }
    }

    /**
     * @return array<string, list<array{file: string, alt: string}>> the products with photos of their own, by name
     */
    private static function ownImages(): array
    {
        return [
            'Kajak turystyczny Vilmar Rzeka 1' => [['file' => 'kayak-green-single-mountain-lake.jpg', 'alt' => 'Jaskrawozielony jednoosobowy kajak na górskim jeziorze']],
            'Kajak turystyczny Dravik Rzeka 1' => [['file' => 'kayak-green-single-autumn-lake.jpg', 'alt' => 'Kajakarz w jasnozielonym jednoosobowym kajaku na jeziorze']],
            'Kajak turystyczny Vilmar Rzeka 2' => [['file' => 'kayak-green-tandem-river.jpg', 'alt' => 'Dwie osoby w zielonym dwuosobowym kajaku na rzece']],
            'Kajak turystyczny Dravik Rzeka 2' => [['file' => 'kayak-green-tandem-river-close.jpg', 'alt' => 'Zielony dwuosobowy kajak z dwiema osobami, ujęcie z bliska']],
            'Narty skiturowe Stavro Grań 95' => [
                ['file' => 'skis-blue-touring-stone-wall.jpg', 'alt' => 'Para niebieskich nart skiturowych z fokami oparta o kamienny mur'],
                ['file' => 'skis-blue-tips-snow.jpg', 'alt' => 'Końcówki niebieskich nart w śniegu'],
                ['file' => 'skier-carrying-blue-skis-ascent.jpg', 'alt' => 'Narciarz niesie niebieskie narty na ramieniu na podejściu'],
            ],
        ];
    }

    public function testTheFiveProductsHaveTheirOwnPhotosInOrder(): void
    {
        $byName = [];
        foreach (self::$catalog->products as $product) {
            $byName[$product->name] = $product;
        }

        foreach (self::ownImages() as $name => $images) {
            self::assertArrayHasKey($name, $byName);
            self::assertSame($images, $byName[$name]->images, $name);
        }
    }

    public function testEveryOtherProductKeepsThePoolPhotoAndTheImagelessRuleOfTheDefinition(): void
    {
        // The rule of the definition before own photos existed, written out here: templates in file order, then
        // brands, then models; imageless when (index + 1) % imagelessEvery == 0, otherwise pool[index % count(pool)].
        $data = Yaml::parseFile(self::FIXTURES.'/catalog.yaml');
        self::assertIsArray($data);
        $every = $data['imagelessEvery'];
        self::assertIsInt($every);
        $templates = $data['templates'];
        self::assertIsArray($templates);

        $expected = [];
        $index = 0;
        foreach ($templates as $template) {
            self::assertIsArray($template);
            $productType = $template['productType'] ?? null;
            $brands = $template['brands'] ?? null;
            $models = $template['models'] ?? null;
            $pool = $template['images'] ?? null;
            self::assertIsString($productType);
            self::assertIsArray($brands);
            self::assertIsArray($models);
            self::assertIsArray($pool);
            $pool = array_values($pool);
            foreach ($brands as $brand) {
                foreach ($models as $model) {
                    self::assertIsString($brand);
                    self::assertIsArray($model);
                    $modelName = $model['name'] ?? null;
                    self::assertIsString($modelName);
                    $picked = $pool[$index % \count($pool)];
                    self::assertIsArray($picked);
                    $expected[$productType.' '.$brand.' '.$modelName] = 0 === ($index + 1) % $every ? [] : [$picked];
                    ++$index;
                }
            }
        }

        self::assertCount(\count($expected), self::$catalog->products);
        $checked = 0;
        foreach (self::$catalog->products as $product) {
            if (isset(self::ownImages()[$product->name])) {
                continue;
            }
            self::assertSame($expected[$product->name], $product->images, $product->name);
            ++$checked;
        }
        self::assertSame(\count($expected) - 5, $checked);

        $imageless = array_keys(array_filter(self::$catalog->products, static fn (DemoProduct $p): bool => [] === $p->images));
        $imagelessBefore = array_keys(array_filter($expected, static fn (array $images): bool => [] === $images));
        self::assertSame(
            array_values(array_diff($imagelessBefore, array_keys(self::ownImages()))),
            array_map(static fn (int $i): string => self::$catalog->products[$i]->name, $imageless),
        );
    }

    public function testVilmarGran95KeepsItsPoolPhotos(): void
    {
        foreach (self::$catalog->products as $product) {
            if ('Narty skiturowe Vilmar Grań 95' === $product->name) {
                self::assertCount(1, $product->images);
                self::assertStringNotContainsString('skis-blue', $product->images[0]['file']);

                return;
            }
        }
        self::fail('No product "Narty skiturowe Vilmar Grań 95".');
    }

    /** @return iterable<string, array{TaxClassCode}> */
    public static function taxClasses(): iterable
    {
        foreach (TaxClassCode::cases() as $class) {
            yield $class->value => [$class];
        }
    }

    #[DataProvider('taxClasses')]
    public function testHasAtLeastOneProductInTaxClass(TaxClassCode $class): void
    {
        $matching = array_filter(
            self::$catalog->products,
            static fn ($product): bool => $class->value === $product->taxClass,
        );

        self::assertNotSame([], $matching);
    }

    /** @return iterable<string, array{string, string, TaxClassCode, list<string>}> */
    public static function classedGroups(): iterable
    {
        yield 'guides' => ['turystyka/nawigacja/przewodniki', 'Przewodnik ', TaxClassCode::PrintedBook, []];
        yield 'maps' => ['turystyka/nawigacja/mapy', 'Mapa turystyczna ', TaxClassCode::PrintedMap, []];
        yield 'freeze-dried meals' => ['turystyka/zywnosc', 'Danie liofilizowane ', TaxClassCode::FreezeDriedMeal, []];
        yield 'energy bars' => ['fitness/odzywki/zywnosc-sportowa', 'Baton energetyczny ', TaxClassCode::EnergyBar, ['Owsiany', 'Daktylowy', 'Proteinowy']];
        yield 'energy gels' => ['fitness/odzywki/zywnosc-sportowa', 'Żel energetyczny ', TaxClassCode::EnergyGel, ['Start', 'Dystans']];
        yield 'protein powders' => ['fitness/odzywki/suplementy', 'Odżywka białkowa ', TaxClassCode::ProteinPowder, ['Serwatka', 'Roślinna']];
        yield 'electrolytes' => ['fitness/odzywki/suplementy', 'Elektrolity w tabletkach ', TaxClassCode::ElectrolyteTablet, ['Nawodnienie']];
    }

    /**
     * @param list<string> $models model names the group must contain; empty means any
     */
    #[DataProvider('classedGroups')]
    public function testGroupHasItsTaxClass(string $categoryPath, string $namePrefix, TaxClassCode $class, array $models): void
    {
        $categoryIds = [];
        foreach (self::$catalog->categories as $category) {
            $categoryIds[$category->id] = $category->slugPath;
        }

        $group = array_filter(
            self::$catalog->products,
            static fn ($product): bool => str_starts_with($product->name, $namePrefix),
        );

        self::assertNotSame([], $group, $namePrefix);
        foreach ($group as $product) {
            self::assertSame($categoryPath, $categoryIds[$product->mainCategoryId], $product->name);
            self::assertSame($class->value, $product->taxClass, $product->name);
        }
        foreach ($models as $model) {
            self::assertNotSame([], array_filter($group, static fn ($product): bool => str_contains($product->name, $model)), $model);
        }
    }

    public function testEveryProductOutsideTheClassifiedGroupsIsStandard(): void
    {
        $prefixes = [];
        foreach (self::classedGroups() as [, $prefix]) {
            $prefixes[] = $prefix;
        }

        foreach (self::$catalog->products as $product) {
            if ([] !== array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($product->name, $prefix))) {
                continue;
            }
            self::assertSame('standard', $product->taxClass, $product->name);
        }
    }

    public function testEveryProductHasTheBrandOfItsNameAndAFullDescription(): void
    {
        $brandOf = [];
        $shortOf = [];
        foreach (DemoCatalogDefinition::fromFile(self::FIXTURES.'/catalog.yaml')->templates as $template) {
            foreach ($template->brands as $brand) {
                foreach ($template->models as $model) {
                    $brandOf[$template->productType.' '.$brand.' '.$model['name']] = $brand;
                    $shortOf[$template->productType.' '.$brand.' '.$model['name']] = $model['description'];
                }
            }
        }

        self::assertCount(191, $brandOf);
        foreach (self::$catalog->products as $product) {
            self::assertSame($brandOf[$product->name], $product->brand, $product->name);
            self::assertSame($brandOf[$product->name], ProductBrand::of($product->brand)->value(), $product->name);

            $description = ProductDescription::of($product->description)->value();
            self::assertSame($product->description, $description, $product->name);
            self::assertLessThanOrEqual(ProductDescription::MAX_LENGTH, mb_strlen($description), $product->name);
            $paragraphs = explode("\n\n", $description);
            self::assertSame($paragraphs, array_map('trim', $paragraphs), $product->name);
            self::assertNotContains('', $paragraphs, $product->name);
            if ($shortOf[$product->name] === $paragraphs[0]) {
                // The sentence of the model, then 2-3 paragraphs of the type.
                self::assertGreaterThanOrEqual(3, \count($paragraphs), $product->name);
                self::assertLessThanOrEqual(4, \count($paragraphs), $product->name);
            } else {
                // The own description of the model, in whole.
                self::assertGreaterThanOrEqual(2, \count($paragraphs), $product->name);
                self::assertLessThanOrEqual(4, \count($paragraphs), $product->name);
                self::assertStringNotContainsString($shortOf[$product->name], $description, $product->name);
            }
        }
    }

    public function testEveryProductHasAtLeastThreeParametersThatPassTheWriteRulesAndNoneNamedLikeAnAxis(): void
    {
        foreach (self::$catalog->products as $product) {
            $parameters = ProductParameters::create(array_map(
                static fn (array $parameter): ProductParameter => ProductParameter::of($parameter['name'], $parameter['value']),
                $product->parameters,
            ));

            self::assertGreaterThanOrEqual(3, $parameters->count(), $product->name);
            self::assertSame($product->parameters, array_map(static fn (ProductParameter $p): array => ['name' => $p->name(), 'value' => $p->value()], $parameters->toList()), $product->name);
            $axisKeys = array_map(static fn (string $axis): string => mb_strtolower(trim($axis)), $product->variantAxes);
            foreach ($parameters->toList() as $parameter) {
                self::assertNotContains($parameter->nameKey(), $axisKeys, $product->name.': '.$parameter->name());
            }
        }
    }

    public function testEveryVariantHasAUniqueSkuStartingWithALetterAndAnEanOfTheRestrictedPrefixTwo(): void
    {
        $skus = [];
        $eans = [];
        foreach (self::$catalog->products as $product) {
            foreach ($product->variants as $variant) {
                $eans[] = $variant['ean'];
                $sku = Sku::optional($variant['sku']);
                self::assertNotNull($sku, $product->name);
                self::assertSame($variant['sku'], $sku->value(), $product->name);
                self::assertMatchesRegularExpression('/^[A-Z]/', $sku->value(), $product->name);
                $skus[] = $sku->value();

                $ean = Ean::optional($variant['ean']);
                self::assertNotNull($ean, $product->name);
                self::assertMatchesRegularExpression('/^2\d{12}$/D', $ean->value(), $product->name);
                self::assertSame('', $ean->gtin(), $product->name);
            }
        }

        self::assertGreaterThanOrEqual(1000, \count($skus));
        self::assertSame($skus, array_values(array_unique($skus)));
        self::assertSame($eans, array_values(array_unique($eans)));
    }

    /**
     * @return iterable<string, array{string, string, string}> the type, the parameter and the unit after the number of the model
     */
    public static function parametersOfModelsWithANumber(): iterable
    {
        yield 'tents: people' => ['Namiot turystyczny ', 'Liczba osób', ''];
        yield 'trekking backpacks: litres' => ['Plecak trekkingowy ', 'Pojemność', ' l'];
        yield 'day backpacks: litres' => ['Plecak dzienny ', 'Pojemność', ' l'];
        yield 'running backpacks: litres' => ['Plecak biegowy ', 'Pojemność', ' l'];
        yield 'thermal bottles: millilitres' => ['Bidon termiczny ', 'Pojemność', ' ml'];
        yield 'headlamps: lumens' => ['Latarka czołowa ', 'Strumień świetlny', ' lm'];
        yield 'exercise mats: millimetres' => ['Mata do ćwiczeń ', 'Grubość', ' mm'];
        yield 'self-inflating mats: centimetres' => ['Mata samopompująca ', 'Grubość', ' cm'];
        yield 'dumbbells: kilograms' => ['Hantle regulowane ', 'Maksymalne obciążenie jednej hantli', ' kg'];
        yield 'protein powders: grams' => ['Odżywka białkowa ', 'Masa opakowania', ' g'];
        yield 'electrolytes: tablets' => ['Elektrolity w tabletkach ', 'Liczba tabletek', ''];
    }

    #[DataProvider('parametersOfModelsWithANumber')]
    public function testParameterAgreesWithTheNumberInTheNameOfTheModel(string $typePrefix, string $parameter, string $unit): void
    {
        $checked = 0;
        foreach (self::$catalog->products as $product) {
            if (!str_starts_with($product->name, $typePrefix)) {
                continue;
            }
            self::assertSame(1, preg_match('/(\d+)$/', $product->name, $matches), $product->name);
            $values = array_column($product->parameters, 'value', 'name');
            self::assertArrayHasKey($parameter, $values, $product->name);
            self::assertSame($matches[1].$unit, $values[$parameter], $product->name);
            ++$checked;
        }

        self::assertGreaterThan(0, $checked, $typePrefix);
    }

    /**
     * @return iterable<string, array{string, string, string, string}> the type, a phrase of a description, the parameter and the text its value holds when the phrase is true
     */
    public static function claimsOfDescriptionsThatOnlySomeModelsOfATypeCanMake(): iterable
    {
        yield 'anti-fog coating of the goggles' => ['Okulary pływackie ', 'przeciwmgiel', 'Powłoka', 'przeciwmgielna'];
        yield 'hook-and-loop fastening of the bike bags' => ['Torba rowerowa ', 'rzepow', 'Mocowanie', 'rzepow'];
        yield 'recreational use of the footballs' => ['Piłka nożna ', 'rekreacyjn', 'Przeznaczenie', 'rekreacyjn'];
        yield 'ski slope of the ski jackets' => ['Kurtka narciarska ', 'stoku', 'Przeznaczenie', 'narciarstwo'];
        yield 'ski slope of the touring skis' => ['Narty skiturowe ', 'stoku', 'Przeznaczenie', 'narciarstwo'];
        yield 'quick drying of the shirts' => ['Koszulka biegowa ', 'szybko schnie', 'Materiał', 'poliester'];
    }

    #[DataProvider('claimsOfDescriptionsThatOnlySomeModelsOfATypeCanMake')]
    public function testDescriptionOfAProductSaysNothingItsParametersDeny(string $typePrefix, string $phrase, string $parameter, string $needle): void
    {
        $checked = 0;
        foreach (self::$catalog->products as $product) {
            if (!str_starts_with($product->name, $typePrefix)) {
                continue;
            }
            ++$checked;
            if (!str_contains(mb_strtolower($product->description), $phrase)) {
                continue;
            }
            $values = array_column($product->parameters, 'value', 'name');
            self::assertStringContainsString($needle, mb_strtolower($values[$parameter] ?? ''), $product->name.': the description says "'.$phrase.'"');
        }

        self::assertGreaterThan(0, $checked, $typePrefix);
    }

    public function testNoDescriptionClaimsWhatTheSetOfTheTouringSkisHolds(): void
    {
        // The photos of Stavro Grań 95 show skis with skins, so no text says what is or is not in the set.
        foreach (self::$catalog->products as $product) {
            if (str_starts_with($product->name, 'Narty skiturowe ')) {
                self::assertStringNotContainsString('bez wiązań', $product->description, $product->name);
                self::assertStringNotContainsString('bez fok', $product->description, $product->name);
                self::assertNotContains('Wiązania i foki', array_column($product->parameters, 'name'), $product->name);
            }
        }
    }

    public function testNoProductHasAnIsbnParameterBecauseTheCodeOfTheVariantIsItsEan(): void
    {
        foreach (self::$catalog->products as $product) {
            self::assertNotContains('isbn', array_map(mb_strtolower(...), array_column($product->parameters, 'name')), $product->name);
        }
    }

    public function testTheTentHalny4HasFourPeople(): void
    {
        foreach (self::$catalog->products as $product) {
            if ('Namiot turystyczny Hallen Halny 4' === $product->name) {
                self::assertContains(['name' => 'Liczba osób', 'value' => '4'], $product->parameters);

                return;
            }
        }
        self::fail('No product "Namiot turystyczny Hallen Halny 4".');
    }

    public function testSomeProductsHaveNoImages(): void
    {
        $imageless = array_filter(self::$catalog->products, static fn ($product): bool => [] === $product->images);

        self::assertNotSame([], $imageless);
    }
}
