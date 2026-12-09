<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Product\IdentityText;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductBrand;
use App\Catalog\Domain\Product\ProductCategories;
use App\Catalog\Domain\Product\ProductChanged;
use App\Catalog\Domain\Product\ProductDescription;
use App\Catalog\Domain\Product\ProductName;
use App\Catalog\Domain\Product\ProductNotPublishable;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\ShortDescription;
use App\Catalog\Domain\Product\Slug;
use App\Catalog\Domain\Product\SlugLocked;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantIdentityLocked;
use App\Catalog\Domain\Product\VariantInUse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Product::edit: the image rule of a published product (K2), the slug lock (K4), the identity of variants after the
 * first publication and the removal of a variant in use (K5).
 */
final class ProductEditTest extends TestCase
{
    private const string NOW = '2026-11-07T09:30:00.123456+00:00';
    private const string BLACK_M = '0192f0c4-0000-7000-8000-000000000001';
    private const string BLACK_XL = '0192f0c4-0000-7000-8000-000000000002';
    private const string NEW_VARIANT = '0192f0c4-0000-7000-8000-000000000003';
    private const string OTHER_CATEGORY = '44444444-4444-4444-8444-444444444444';

    private const string LOCKED_VALUE = ' nie może zmienić wartości po pierwszej publikacji. Popraw tylko wielkość liter albo dodaj nowy wariant i usuń stary.';
    private const string LOCKED_VALUE_REFUSED = ' nie może zmienić wartości po pierwszej publikacji. Zapisana wartość ma znaki niedozwolone: usuń je albo zastąp odstępem i popraw tylko wielkość liter, albo dodaj nowy wariant i usuń stary.';
    private const array AXES = ['Kolor', 'Rozmiar'];
    private const array VARIANTS = [
        ['id' => self::BLACK_M, 'values' => ['czarne', 'M']],
        ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
    ];

    public function testEditReplacesTheDataAndRecordsProductChangedWithTheNewSlug(): void
    {
        $product = StoredProducts::product();

        $this->edit($product, name: 'Buty trailowe', slug: 'buty-trailowe', description: 'Na szlak', imageAlts: ['bok', 'przód'], taxClass: TaxClassCode::EnergyBar);

        self::assertSame('Buty trailowe', $product->name()->value());
        self::assertSame('buty-trailowe', $product->slug()->value());
        self::assertSame('Na szlak', $product->shortDescription()->value());
        self::assertSame(self::OTHER_CATEGORY, $product->categories()->main()->toString());
        self::assertSame(TaxClassCode::EnergyBar, $product->taxClass());
        self::assertSame(['bok', 'przód'], array_map(static fn ($image): string => $image->alt(), $product->images()->toList()));
        self::assertSame(ProductStatus::Draft, $product->status());
        $events = $product->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(ProductChanged::class, $events[0]);
        self::assertSame(StoredProducts::PRODUCT_ID, $events[0]->productId);
        self::assertSame('buty-trailowe', $events[0]->slug);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $events[0]->occurredAt());
        self::assertSame([StoredProducts::CATEGORY_ID], $events[0]->leftCategoryIds, 'the listing the product left');
    }

    public function testEditReplacesTheBrandTheDescriptionAndTheParametersInTheirOrder(): void
    {
        $product = StoredProducts::product();

        $this->edit($product, brand: 'Hallen', longDescription: "Pierwszy akapit.\n\nDrugi akapit.", parameters: [['name' => 'Waga', 'value' => '2,4 kg'], ['name' => 'Liczba osób', 'value' => '4']]);

        self::assertSame('Hallen', $product->brand()->value());
        self::assertSame("Pierwszy akapit.\n\nDrugi akapit.", $product->description()->value());
        self::assertSame([['Waga', '2,4 kg'], ['Liczba osób', '4']], array_map(
            static fn (ProductParameter $parameter): array => [$parameter->name(), $parameter->value()],
            $product->parameters()->toList(),
        ));
    }

    public function testAnEditAndAPublicationOfOneUnitOfWorkRecordOneChangeWithTheSlugAndTheCategoriesLeftAfterBoth(): void
    {
        $product = StoredProducts::product();

        $this->edit($product, slug: 'buty-trailowe');
        $product->publish(new \DateTimeImmutable(self::NOW));

        $events = $product->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(ProductChanged::class, $events[0]);
        self::assertSame('buty-trailowe', $events[0]->slug);
        self::assertSame([StoredProducts::CATEGORY_ID], $events[0]->leftCategoryIds, 'the publication keeps the category the edit left');
    }

    public function testEditRemovesTheContentWhenTheNewValuesAreEmpty(): void
    {
        $product = StoredProducts::product(brand: 'Hallen', description: 'Opis', parameters: [['name' => 'Waga', 'value' => '1 kg']]);

        $this->edit($product);

        self::assertSame('', $product->brand()->value());
        self::assertSame('', $product->description()->value());
        self::assertTrue($product->parameters()->isEmpty());
    }

    public function testAChangeOfOnlyTheBrandTheDescriptionOrTheParametersRecordsProductChangedOnce(): void
    {
        $changes = [
            fn (Product $product) => $this->edit($product, brand: 'Hallen'),
            fn (Product $product) => $this->edit($product, longDescription: 'Opis'),
            fn (Product $product) => $this->edit($product, parameters: [['name' => 'Waga', 'value' => '1 kg']]),
        ];
        foreach ($changes as $change) {
            $product = StoredProducts::published();

            $change($product);

            $events = $product->releaseEvents();
            self::assertCount(1, $events);
            self::assertInstanceOf(ProductChanged::class, $events[0]);
        }
    }

    public function testTheBrandTheDescriptionAndTheParametersAreNotPartOfTheIdentityOfAPublishedProduct(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        $this->edit($product, brand: 'Inna marka', longDescription: 'Nowy opis', parameters: [['name' => 'Waga', 'value' => '1 kg']], axes: self::AXES, variants: self::VARIANTS);

        self::assertSame('Inna marka', $product->brand()->value());
    }

    public function testAnUnchangedEditStillRecordsProductChanged(): void
    {
        $product = StoredProducts::published();

        $this->edit($product);

        self::assertCount(1, $product->releaseEvents());
    }

    public function testEditOfAPublishedProductRemovingItsLastImageIsNotPublishableAndChangesNothing(): void
    {
        $product = StoredProducts::published(imageAlts: ['front', 'back']);

        try {
            $this->edit($product, name: 'Inna nazwa', imageAlts: []);
            self::fail('Expected ProductNotPublishable.');
        } catch (ProductNotPublishable $e) {
            self::assertSame('Opublikowany produkt musi mieć co najmniej jedno zdjęcie.', $e->getMessage());
        }

        self::assertSame('Buty biegowe', $product->name()->value());
        self::assertCount(2, $product->images()->toList());
        self::assertSame([], $product->releaseEvents());
    }

    public function testEditOfAPublishedProductWithoutImagesSavesWithoutAnImage(): void
    {
        $product = StoredProducts::published(imageAlts: []);

        $this->edit($product, name: 'Nowa nazwa', imageAlts: []);

        self::assertSame('Nowa nazwa', $product->name()->value());
        self::assertTrue($product->images()->isEmpty());
        self::assertCount(1, $product->releaseEvents());
    }

    public function testADraftCanLoseAllItsImages(): void
    {
        foreach ([StoredProducts::product(), StoredProducts::unpublished()] as $product) {
            $this->edit($product, imageAlts: []);

            self::assertTrue($product->images()->isEmpty());
        }
    }

    public function testSlugOfANeverPublishedProductCanChange(): void
    {
        $product = StoredProducts::product();

        $this->edit($product, slug: 'nowy-slug');

        self::assertSame('nowy-slug', $product->slug()->value());
    }

    public function testSlugIsLockedAfterTheFirstPublicationAlsoAfterUnpublication(): void
    {
        foreach ([StoredProducts::published(), StoredProducts::unpublished()] as $product) {
            try {
                $this->edit($product, name: 'Inna nazwa', slug: 'nowy-slug');
                self::fail('Expected SlugLocked.');
            } catch (SlugLocked $e) {
                self::assertSame('Slug produktu nie może się zmienić po pierwszej publikacji.', $e->getMessage());
            }

            self::assertSame(StoredProducts::SLUG, $product->slug()->value());
            self::assertSame('Buty biegowe', $product->name()->value());
            self::assertSame([], $product->releaseEvents());
        }
    }

    public function testTheSameSlugIsAcceptedAfterThePublication(): void
    {
        $product = StoredProducts::published();

        $this->edit($product, slug: StoredProducts::SLUG, name: 'Inna nazwa');

        self::assertSame('Inna nazwa', $product->name()->value());
    }

    public function testAfterThePublicationAChangeOfCaseOrOuterSpacesOfAValueKeepsTheVariant(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        $this->edit($product, axes: ['kolor', 'ROZMIAR'], variants: [
            ['id' => self::BLACK_M, 'values' => ['Czarne', 'm']],
            ['id' => self::BLACK_XL, 'values' => [' czarne ', 'XL']],
        ]);

        self::assertSame(['kolor', 'ROZMIAR'], $product->variantAxes()->names());
        self::assertSame(
            [self::BLACK_M => 'Czarne, m', self::BLACK_XL => 'czarne, XL'],
            $this->labels($product),
        );
    }

    public function testAfterThePublicationTheCodesOfAVariantCanBeChangedAddedAndRemovedAndEachChangeIsAChangeOfTheProduct(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M'], 'sku' => 'BUT-M', 'ean' => '5901234123457'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        $this->edit($product, axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M'], 'sku' => 'but-m-2'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL'], 'sku' => 'BUT-XL', 'ean' => '59012344'],
        ]);

        self::assertSame(
            [self::BLACK_M => ['BUT-M-2', null], self::BLACK_XL => ['BUT-XL', '59012344']],
            $this->codes($product),
        );
        $events = $product->releaseEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(ProductChanged::class, $events[0]);
    }

    public function testAfterThePublicationTheCodesStayWhenOnlyTheCaseOfTheValuesChanges(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M'], 'sku' => 'BUT-M', 'ean' => '5901234123457'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL'], 'sku' => 'BUT-XL'],
        ]);

        $this->edit($product, axes: ['kolor', 'ROZMIAR'], variants: [
            ['id' => self::BLACK_M, 'values' => ['Czarne', 'm'], 'sku' => 'BUT-M', 'ean' => '5901234123457'],
            ['id' => self::BLACK_XL, 'values' => [' czarne ', 'XL'], 'sku' => 'BUT-XL'],
        ]);

        self::assertSame([self::BLACK_M => ['BUT-M', '5901234123457'], self::BLACK_XL => ['BUT-XL', null]], $this->codes($product));
    }

    public function testAfterThePublicationTheCodesDoNotLetAVariantChangeItsValues(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M'], 'sku' => 'BUT-M'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        $this->expectException(VariantIdentityLocked::class);

        $this->edit($product, axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'L'], 'sku' => 'BUT-M'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);
    }

    public function testADraftKeepsTheCodesOfTheVariantsThatStayWhenItsAxesAndValuesChange(): void
    {
        $product = StoredProducts::product(axes: self::AXES, variants: [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M'], 'sku' => 'BUT-M', 'ean' => '5901234123457'],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL'], 'sku' => 'BUT-XL'],
        ]);

        // One axis removed, the other renamed, a value changed, a variant added without codes.
        $this->edit($product, axes: ['Rozmiar'], variants: [
            ['id' => self::BLACK_XL, 'values' => ['XXL'], 'sku' => 'BUT-XL'],
            ['id' => self::BLACK_M, 'values' => ['M'], 'sku' => 'BUT-M', 'ean' => '5901234123457'],
            ['id' => self::NEW_VARIANT, 'values' => ['S']],
        ]);

        self::assertSame(
            [self::BLACK_XL => ['BUT-XL', null], self::BLACK_M => ['BUT-M', '5901234123457'], self::NEW_VARIANT => [null, null]],
            $this->codes($product),
        );
    }

    public function testAfterThePublicationAChangedValueOfAKeptVariantIsLocked(): void
    {
        foreach ([StoredProducts::published(axes: self::AXES, variants: self::VARIANTS), StoredProducts::unpublished(axes: self::AXES, variants: self::VARIANTS)] as $product) {
            try {
                $this->edit($product, axes: self::AXES, variants: [
                    ['id' => self::BLACK_M, 'values' => ['czarne', 'L']],
                    ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
                ]);
                self::fail('Expected VariantIdentityLocked.');
            } catch (VariantIdentityLocked $e) {
                self::assertSame(
                    'Wariant „czarne, M” nie może zmienić wartości po pierwszej publikacji. Popraw tylko wielkość liter albo dodaj nowy wariant i usuń stary.',
                    $e->getMessage(),
                );
            }

            self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
            self::assertSame([], $product->releaseEvents());
        }
    }

    public function testAfterThePublicationMToXlOnTheSameVariantIsLockedEvenWhenTheOldOneIsRemoved(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        $this->expectException(VariantIdentityLocked::class);

        $this->edit($product, axes: self::AXES, variants: [['id' => self::BLACK_M, 'values' => ['czarne', 'XL']]]);
    }

    /**
     * @return iterable<string, array{list<string>, list<array{id: string, values: list<string>}>, string}>
     */
    public static function axisChanges(): iterable
    {
        $axesMessage = 'Po pierwszej publikacji nie można dodać, usunąć ani przestawić osi wariantów.';

        yield 'a removed axis' => [['Kolor'], [['id' => self::NEW_VARIANT, 'values' => ['czarne']]], $axesMessage];
        yield 'reordered axes' => [
            ['Rozmiar', 'Kolor'],
            [['id' => self::BLACK_M, 'values' => ['M', 'czarne']], ['id' => self::BLACK_XL, 'values' => ['XL', 'czarne']]],
            $axesMessage,
        ];
        yield 'a renamed axis' => [
            ['Barwa', 'Rozmiar'],
            self::VARIANTS,
            'Oś „Kolor” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter.',
        ];
    }

    /**
     * @param list<string>                                  $axes
     * @param list<array{id: string, values: list<string>}> $variants
     */
    #[DataProvider('axisChanges')]
    public function testAfterThePublicationAxesCannotBeAddedRemovedReorderedOrRenamed(array $axes, array $variants, string $message): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        try {
            $this->edit($product, axes: $axes, variants: $variants);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame(self::AXES, $product->variantAxes()->names());
        self::assertSame([], $product->releaseEvents());
    }

    public function testAfterThePublicationAnAxisCannotBeAdded(): void
    {
        $product = StoredProducts::published(axes: ['Kolor'], variants: [['id' => self::BLACK_M, 'values' => ['czarne']]]);

        try {
            $this->edit($product, axes: self::AXES, variants: [self::VARIANTS[0]]);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame('Po pierwszej publikacji nie można dodać, usunąć ani przestawić osi wariantów.', $e->getMessage());
        }

        self::assertSame(['Kolor'], $product->variantAxes()->names());
    }

    /**
     * The identity of a published product compares the stored texts trimmed by the rule of texts (T2), so an axis or a
     * value stored with characters the rule trims is kept by the same text without them.
     */
    public function testAfterThePublicationAStoredTextIsComparedTrimmedByTheRule(): void
    {
        $product = StoredProducts::publishedAsStored(["Kolor\u{2060}", "\u{FEFF}Rozmiar"], [
            ['id' => self::BLACK_M, 'values' => ["czarne\u{200B}", "\u{AD}M"]],
            ['id' => self::BLACK_XL, 'values' => ["czarne\u{200B}", 'XL']],
        ]);

        $this->edit($product, axes: self::AXES, variants: self::VARIANTS);

        self::assertSame(self::AXES, $product->variantAxes()->names());
        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
    }

    /**
     * @return iterable<string, array{list<string>, list<array{id: string, values: list<string>}>, string}>
     */
    public static function changesOfAStoredIdentity(): iterable
    {
        yield 'a value stored with U+200B changed' => [self::AXES, [['id' => self::BLACK_M, 'values' => ['białe', 'M']], self::VARIANTS[1]], 'Wariant „czarne, M” nie może zmienić wartości po pierwszej publikacji. Popraw tylko wielkość liter albo dodaj nowy wariant i usuń stary.'];
        yield 'an axis stored with U+2060 renamed' => [['Barwa', 'Rozmiar'], self::VARIANTS, 'Oś „Kolor” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter.'];
        yield 'a valid value changed while a refused one of another variant is corrected' => [self::AXES, [['id' => self::BLACK_M, 'values' => ['czarne', 'M']], ['id' => self::BLACK_XL, 'values' => ['czarne', 'L']]], 'Wariant „czarne, XL” nie może zmienić wartości po pierwszej publikacji. Popraw tylko wielkość liter albo dodaj nowy wariant i usuń stary.'];
    }

    /**
     * @param list<string>                                  $axes
     * @param list<array{id: string, values: list<string>}> $variants
     */
    #[DataProvider('changesOfAStoredIdentity')]
    public function testAfterThePublicationAStoredTextTheRuleTakesKeepsItsIdentity(array $axes, array $variants, string $message): void
    {
        $product = StoredProducts::publishedAsStored(["Kolor\u{2060}", 'Rozmiar'], [
            ['id' => self::BLACK_M, 'values' => ["czarne\u{200B}", "M\u{9F}"]],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        try {
            $this->edit($product, axes: $axes, variants: $variants);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * A stored axis or value the rule refuses (a forbidden character, or no visible character) has no identity to keep:
     * its correction is accepted after the publication.
     */
    public function testAfterThePublicationAStoredTextTheRuleRefusesMayBeCorrected(): void
    {
        $product = StoredProducts::publishedAsStored(["Ko\tlor", "\u{200B}"], [
            ['id' => self::BLACK_M, 'values' => ["czar\u{9F}ne", 'M']],
            ['id' => self::BLACK_XL, 'values' => ["\u{3164}", 'XL']],
        ]);

        $this->edit($product, axes: self::AXES, variants: self::VARIANTS);

        self::assertSame(self::AXES, $product->variantAxes()->names());
        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
    }

    /**
     * @return iterable<string, array{list<string>, list<array{id: string, values: list<string>}>, string}>
     */
    public static function changesOfAStoredTextTheRuleRefuses(): iterable
    {
        yield 'an axis with a tab renamed' => [['Materiał', 'Rozmiar'], self::VARIANTS, 'Oś „Kolor” nie może zmienić nazwy po pierwszej publikacji. Zapisana nazwa ma znaki niedozwolone: usuń je albo zastąp odstępem i popraw tylko wielkość liter.'];
        yield 'reordered axes, one with a tab' => [['Rozmiar', 'Kolor'], [['id' => self::BLACK_M, 'values' => ['M', 'czarne']], ['id' => self::BLACK_XL, 'values' => ['XL', 'czarne']]], 'Po pierwszej publikacji nie można dodać, usunąć ani przestawić osi wariantów.'];
        yield 'a value with U+009F changed' => [self::AXES, [['id' => self::BLACK_M, 'values' => ['zielone', 'M']], self::VARIANTS[1]], 'Wariant „czarne, M” nie może zmienić wartości po pierwszej publikacji. Zapisana wartość ma znaki niedozwolone: usuń je albo zastąp odstępem i popraw tylko wielkość liter, albo dodaj nowy wariant i usuń stary.'];
    }

    /**
     * A stored text the rule refuses for a forbidden character keeps the text without forbidden characters and white
     * space: any other text is a change of the identity.
     *
     * @param list<string>                                  $axes
     * @param list<array{id: string, values: list<string>}> $variants
     */
    #[DataProvider('changesOfAStoredTextTheRuleRefuses')]
    public function testAfterThePublicationAStoredTextTheRuleRefusesMayOnlyBeCorrected(array $axes, array $variants, string $message): void
    {
        $product = StoredProducts::publishedAsStored(["Kol\tor", 'Rozmiar'], [
            ['id' => self::BLACK_M, 'values' => ["czar\u{9F}ne", 'M']],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        try {
            $this->edit($product, axes: $axes, variants: $variants);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{list<string>}> two axis names stored before the rule of texts that repeat each
     *                                               other once the forbidden characters are spaces and the ends are
     *                                               trimmed (T2), without regard to case
     */
    public static function storedAxesThatRepeatEachOther(): iterable
    {
        yield 'U+200B at the end of the second' => [['Kolor', "Kolor\u{200B}"]];
        yield 'U+009F at the end of the second' => [['Kolor', "Kolor\u{9F}"]];
        yield 'U+009F before the one letter of the second' => [['A', "\u{9F}A"]];
    }

    /**
     * Of two stored axis names that repeat each other, the first stays locked and the second takes a new name once (E7:
     * the field has to be fixed and the fix has to save); the axes keep their count and order, the variants their
     * identifiers and values. Once saved, the names differ and K5 locks both again: a new name of either is refused
     * with the usual detail, a change of case is not.
     *
     * @param list<string> $stored
     */
    #[DataProvider('storedAxesThatRepeatEachOther')]
    public function testAfterThePublicationTheSecondOfTwoStoredAxesThatRepeatEachOtherTakesANewNameOnce(array $stored): void
    {
        $product = StoredProducts::publishedAsStored($stored, self::VARIANTS);
        $first = IdentityText::shown($stored[0]);
        try {
            $this->edit($product, axes: ['Barwa', 'Rozmiar'], variants: self::VARIANTS);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame(\sprintf('Oś „%s” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter. Nową nazwę może dostać tylko druga oś, która powtarza tę nazwę.', $first), $e->getMessage());
        }

        $this->edit($product, description: 'Nowy opis', axes: [$first, 'Rozmiar'], variants: self::VARIANTS);

        self::assertSame([$first, 'Rozmiar'], $product->variantAxes()->names());
        self::assertSame('Nowy opis', $product->shortDescription()->value());
        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
        $product->releaseEvents();

        foreach ([[[$first, 'Materiał'], 'Rozmiar'], [['Barwa', 'Rozmiar'], $first]] as [$axes, $locked]) {
            try {
                $this->edit($product, axes: $axes, variants: self::VARIANTS);
                self::fail('Expected VariantIdentityLocked.');
            } catch (VariantIdentityLocked $e) {
                self::assertSame(\sprintf('Oś „%s” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter.', $locked), $e->getMessage());
            }
        }
        self::assertSame([$first, 'Rozmiar'], $product->variantAxes()->names());
        self::assertSame([], $product->releaseEvents());

        $this->edit($product, axes: [mb_strtolower($first), 'ROZMIAR'], variants: self::VARIANTS);

        self::assertSame([mb_strtolower($first), 'ROZMIAR'], $product->variantAxes()->names());
        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
    }

    /**
     * @return iterable<string, array{list<string>, list<array{id: string, values: list<string>}>, string}>
     */
    public static function changesOfTheFirstOfTwoRepeatedAxes(): iterable
    {
        $first = 'Oś „Kolor” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter. Nową nazwę może dostać tylko druga oś, która powtarza tę nazwę.';

        yield 'the first renamed' => [['Barwa', 'Kolor'], self::VARIANTS, $first];
        yield 'both renamed' => [['Barwa', 'Rozmiar'], self::VARIANTS, $first];
        yield 'reordered, the second renamed' => [['Rozmiar', 'Kolor'], [['id' => self::BLACK_M, 'values' => ['M', 'czarne']], ['id' => self::BLACK_XL, 'values' => ['XL', 'czarne']]], $first];
        yield 'the second removed' => [['Kolor'], [['id' => self::BLACK_M, 'values' => ['czarne']]], 'Po pierwszej publikacji nie można dodać, usunąć ani przestawić osi wariantów.'];
    }

    /**
     * The first of two stored axes with one identity keeps its lock, also when the second takes a new name in the same
     * edit; an axis is not removed or reordered.
     *
     * @param list<string>                                  $axes
     * @param list<array{id: string, values: list<string>}> $variants
     */
    #[DataProvider('changesOfTheFirstOfTwoRepeatedAxes')]
    public function testAfterThePublicationTheFirstOfTwoStoredAxesWithOneIdentityStaysLocked(array $axes, array $variants, string $message): void
    {
        $product = StoredProducts::publishedAsStored(['Kolor', "Kolor\u{200B}"], self::VARIANTS);

        try {
            $this->edit($product, axes: $axes, variants: $variants);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame(['Kolor', "Kolor\u{200B}"], $product->variantAxes()->names());
        self::assertSame([], $product->releaseEvents());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function storedAxesWithTwoIdentities(): iterable
    {
        yield 'two names' => [self::AXES];
        yield 'a space inside is part of the name' => [['Kolor', 'Ko lor']];
        yield 'a forbidden character, corrected to another name' => [['Kolor', "Roz\tmiar"]];
        // A forbidden character is a space in the comparison: these names repeat the first only without it.
        yield 'U+009F inside the second' => [['Kolor', "Kol\u{9F}or"]];
        yield 'U+009F before a space inside the second' => [['Kolor', "Ko\u{9F} lor"]];
    }

    /**
     * Only two stored names with one identity open the new name of the second: otherwise the second axis is locked
     * with the usual detail.
     *
     * @param list<string> $stored
     */
    #[DataProvider('storedAxesWithTwoIdentities')]
    public function testAfterThePublicationTheSecondOfTwoStoredAxesWithTwoIdentitiesStaysLocked(array $stored): void
    {
        $product = StoredProducts::publishedAsStored($stored, self::VARIANTS);

        try {
            $this->edit($product, axes: ['Kolor', 'Materiał'], variants: self::VARIANTS);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertStringStartsWith(\sprintf('Oś „%s” nie może zmienić nazwy po pierwszej publikacji. ', IdentityText::shown($stored[1])), $e->getMessage());
            self::assertStringNotContainsString('druga oś', $e->getMessage());
        }

        self::assertSame($stored, $product->variantAxes()->names());
    }

    /**
     * @return iterable<string, array{string, string}> the stored second axis name with a forbidden character and the
     *                                                 correction that does not repeat the first
     */
    public static function secondAxesWithAForbiddenCharacterAndTheirCorrection(): iterable
    {
        yield 'U+009F inside' => ["Kol\u{9F}or", 'Kol or'];
        yield 'U+009F before a space inside' => ["Ko\u{9F} lor", 'Ko lor'];
    }

    /**
     * A second axis name with a forbidden character that does not repeat the first once the character is a space keeps
     * its correction (the usual way out), and the detail of a new name says so.
     */
    #[DataProvider('secondAxesWithAForbiddenCharacterAndTheirCorrection')]
    public function testAfterThePublicationASecondAxisThatDoesNotRepeatTheFirstTakesOnlyItsCorrection(string $stored, string $correction): void
    {
        $product = StoredProducts::publishedAsStored(['Kolor', $stored], self::VARIANTS);
        try {
            $this->edit($product, axes: ['Kolor', 'Materiał'], variants: self::VARIANTS);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame(\sprintf('Oś „%s” nie może zmienić nazwy po pierwszej publikacji. Zapisana nazwa ma znaki niedozwolone: usuń je albo zastąp odstępem i popraw tylko wielkość liter.', IdentityText::shown($stored)), $e->getMessage());
        }

        $this->edit($product, axes: ['Kolor', $correction], variants: self::VARIANTS);

        self::assertSame(['Kolor', $correction], $product->variantAxes()->names());
        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL'], $this->labels($product));
    }

    public function testAfterThePublicationANewVariantIsAccepted(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        $this->edit($product, axes: self::AXES, variants: [...self::VARIANTS, ['id' => self::NEW_VARIANT, 'values' => ['białe', 'M']]]);

        self::assertSame([self::BLACK_M => 'czarne, M', self::BLACK_XL => 'czarne, XL', self::NEW_VARIANT => 'białe, M'], $this->labels($product));
    }

    public function testANeverPublishedDraftChangesValuesAndAxesFreely(): void
    {
        $product = StoredProducts::product(axes: self::AXES, variants: self::VARIANTS);

        $this->edit($product, axes: ['Długość', 'Kolor'], variants: [
            ['id' => self::BLACK_XL, 'values' => ['krótkie', 'zielone']],
            ['id' => self::BLACK_M, 'values' => ['długie', 'zielone']],
        ]);

        self::assertSame(['Długość', 'Kolor'], $product->variantAxes()->names());
        self::assertSame([self::BLACK_XL => 'krótkie, zielone', self::BLACK_M => 'długie, zielone'], $this->labels($product));

        // An axis added to a product without axes keeps the id of the default variant.
        $default = StoredProducts::product();
        $this->edit($default, axes: ['Kolor'], variants: [['id' => '33333333-3333-4333-8333-333333333333', 'values' => ['czarne']], ['id' => self::NEW_VARIANT, 'values' => ['białe']]]);
        self::assertSame(['33333333-3333-4333-8333-333333333333' => 'czarne', self::NEW_VARIANT => 'białe'], $this->labels($default));
    }

    /**
     * The detail names the stored text as a person reads it: without the characters the rule forbids and without the
     * ones it trims from the ends, and a stored text with forbidden characters is told what its correction may be.
     */
    public function testTheDetailOfALockedVariantHasNeitherForbiddenNorTrimmedCharacters(): void
    {
        $product = StoredProducts::publishedAsStored(["Kolor\u{2060}", 'Rozmiar'], [
            ['id' => self::BLACK_M, 'values' => ["\u{200B}czarne\u{FEFF}", "M\u{AD}"]],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        try {
            $this->edit($product, axes: self::AXES, variants: [['id' => self::BLACK_M, 'values' => ['czarne', 'L']], self::VARIANTS[1]]);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame('Wariant „czarne, M”'.self::LOCKED_VALUE, $e->getMessage());
        }
    }

    public function testTheDetailOfALockedVariantWithAForbiddenCharacterInAnyValueNamesTheCorrection(): void
    {
        $product = StoredProducts::publishedAsStored(self::AXES, [
            ['id' => self::BLACK_M, 'values' => ['czarne', "M\u{2028}"]],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        try {
            $this->edit($product, axes: self::AXES, variants: [['id' => self::BLACK_M, 'values' => ['czarne', 'L']], self::VARIANTS[1]]);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame('Wariant „czarne, M”'.self::LOCKED_VALUE_REFUSED, $e->getMessage());
        }
    }

    public function testTheDetailOfALockedAxisHasNoTrimmedCharacters(): void
    {
        $product = StoredProducts::publishedAsStored(["\u{200B}Kolor\u{2060}", 'Rozmiar'], [
            ['id' => self::BLACK_M, 'values' => ['czarne', 'M']],
            ['id' => self::BLACK_XL, 'values' => ['czarne', 'XL']],
        ]);

        try {
            $this->edit($product, axes: ['Barwa', 'Rozmiar'], variants: self::VARIANTS);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame('Oś „Kolor” nie może zmienić nazwy po pierwszej publikacji. Popraw tylko wielkość liter.', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, bool}> the stored values, the values given and
     *                                                                   whether the detail names the correction of
     *                                                                   forbidden characters
     */
    public static function culpritsOfALockedVariant(): iterable
    {
        // The value that has no text to keep is not the cause: the changed value M is, and it is a clean text.
        yield 'a forbidden character in a value without a visible character, the clean value changed' => [["\u{9F}", 'M'], ['x', 'L'], false];
        yield 'a forbidden character in another value that keeps its text, the clean value changed' => [["czar\u{9F}ne", 'M'], ['czarne', 'L'], false];
        yield 'the value with the forbidden character changed' => [["czar\u{9F}ne", 'M'], ['zielone', 'M'], true];
        yield 'the value with the forbidden character changed next to a value without a visible character' => [["\u{3164}", "M\u{9F}"], ['x', 'L'], true];
        yield 'both values changed, one with a forbidden character' => [["czar\u{9F}ne", 'M'], ['zielone', 'L'], true];
    }

    /**
     * The correction of forbidden characters is named only when the value that causes the refusal has them.
     *
     * @param list<string> $stored
     * @param list<string> $given
     */
    #[DataProvider('culpritsOfALockedVariant')]
    public function testTheDetailOfALockedVariantNamesTheCorrectionOnlyForTheValueThatCausesTheRefusal(array $stored, array $given, bool $named): void
    {
        $product = StoredProducts::publishedAsStored(self::AXES, [['id' => self::BLACK_M, 'values' => $stored]]);

        try {
            $this->edit($product, axes: self::AXES, variants: [['id' => self::BLACK_M, 'values' => $given]]);
            self::fail('Expected VariantIdentityLocked.');
        } catch (VariantIdentityLocked $e) {
            self::assertSame($named, str_contains($e->getMessage(), 'znaki niedozwolone'), $e->getMessage());
            self::assertStringEndsWith($named ? self::LOCKED_VALUE_REFUSED : self::LOCKED_VALUE, $e->getMessage());
        }
    }

    public function testRemovalOfAVariantInUseNamesTheStoredLabelWithoutForbiddenOrTrimmedCharacters(): void
    {
        $product = StoredProducts::publishedAsStored(self::AXES, [
            ['id' => self::BLACK_M, 'values' => ["\u{200B}czar\u{9F}ne", 'M']],
            ['id' => self::BLACK_XL, 'values' => ['czarne', "XL\u{2060}"]],
        ]);

        try {
            $this->edit($product, axes: self::AXES, variants: [self::VARIANTS[1]], inUse: [self::BLACK_M]);
            self::fail('Expected VariantInUse.');
        } catch (VariantInUse $e) {
            self::assertSame('Wariant „czarne, M” ma stan magazynowy albo rezerwacje. Najpierw skoryguj stan do zera.', $e->getMessage());
        }
    }

    public function testRemovalOfAVariantInUseWithoutAVisibleValueIsNotTheDefaultVariant(): void
    {
        $product = StoredProducts::publishedAsStored(['Kolor'], [
            ['id' => self::BLACK_M, 'values' => ["\u{200B}"]],
            ['id' => self::BLACK_XL, 'values' => ['czarne']],
        ]);

        try {
            $this->edit($product, axes: ['Kolor'], variants: [['id' => self::BLACK_XL, 'values' => ['czarne']]], inUse: [self::BLACK_M]);
            self::fail('Expected VariantInUse.');
        } catch (VariantInUse $e) {
            self::assertSame('Wariant bez widocznej wartości ma stan magazynowy albo rezerwacje. Najpierw skoryguj stan do zera.', $e->getMessage());
        }
    }

    public function testRemovalOfAVariantInUseIsRefusedWithItsLabel(): void
    {
        // Also before the first publication: the stock stays in Inventory.
        foreach ([StoredProducts::product(axes: self::AXES, variants: self::VARIANTS), StoredProducts::published(axes: self::AXES, variants: self::VARIANTS)] as $product) {
            try {
                $this->edit($product, axes: self::AXES, variants: [self::VARIANTS[0]], inUse: [self::BLACK_M, self::BLACK_XL]);
                self::fail('Expected VariantInUse.');
            } catch (VariantInUse $e) {
                self::assertSame('Wariant „czarne, XL” ma stan magazynowy albo rezerwacje. Najpierw skoryguj stan do zera.', $e->getMessage());
            }

            self::assertCount(2, $product->variants()->toList());
            self::assertSame([], $product->releaseEvents());
        }
    }

    public function testRemovalOfTheDefaultVariantInUseNamesTheDefaultVariant(): void
    {
        $product = StoredProducts::product();

        try {
            $this->edit($product, axes: ['Kolor'], variants: [['id' => self::NEW_VARIANT, 'values' => ['czarne']]], inUse: ['33333333-3333-4333-8333-333333333333']);
            self::fail('Expected VariantInUse.');
        } catch (VariantInUse $e) {
            self::assertSame('Wariant domyślny ma stan magazynowy albo rezerwacje. Najpierw skoryguj stan do zera.', $e->getMessage());
        }
    }

    public function testRemovalOfAVariantWithoutStockIsAcceptedAndKeptVariantsInUseDoNotMatter(): void
    {
        $product = StoredProducts::published(axes: self::AXES, variants: self::VARIANTS);

        $this->edit($product, axes: self::AXES, variants: [self::VARIANTS[0]], inUse: [self::BLACK_M]);

        self::assertSame([self::BLACK_M => 'czarne, M'], $this->labels($product));
    }

    /**
     * @param list<array{name: string, value: string}>                                       $parameters
     * @param list<string>                                                                   $imageAlts
     * @param list<string>                                                                   $axes
     * @param list<array{id: string, values: list<string>, sku?: string, ean?: string}>|null $variants   null: the variants of the product
     * @param list<string>                                                                   $inUse
     */
    private function edit(
        Product $product,
        string $name = 'Buty biegowe',
        string $slug = StoredProducts::SLUG,
        string $description = '',
        string $brand = '',
        string $longDescription = '',
        array $parameters = [],
        array $imageAlts = ['front'],
        TaxClassCode $taxClass = TaxClassCode::Standard,
        ?array $axes = null,
        ?array $variants = null,
        array $inUse = [],
    ): void {
        $product->edit(
            ProductName::of($name),
            new Slug($slug),
            ShortDescription::of($description),
            ProductBrand::of($brand),
            ProductDescription::of($longDescription),
            ProductParameters::create(array_map(static fn (array $parameter): ProductParameter => ProductParameter::of($parameter['name'], $parameter['value']), $parameters)),
            ProductCategories::create(CategoryId::fromString(self::OTHER_CATEGORY)),
            $taxClass,
            StoredProducts::images($imageAlts),
            null === $variants ? $product->variants() : StoredProducts::variants($axes ?? [], $variants),
            array_map(VariantId::fromString(...), $inUse),
            new \DateTimeImmutable(self::NOW),
        );
    }

    /**
     * @return array<string, array{string|null, string|null}> the SKU and the EAN of every variant by its id, in order
     */
    private function codes(Product $product): array
    {
        $codes = [];
        foreach ($product->variants()->toList() as $variant) {
            $codes[$variant->id()->toString()] = [$variant->sku()?->value(), $variant->ean()?->value()];
        }

        return $codes;
    }

    /**
     * @return array<string, string>
     */
    private function labels(Product $product): array
    {
        $labels = [];
        foreach ($product->variants()->toList() as $variant) {
            $labels[$variant->id()->toString()] = $variant->label();
        }

        return $labels;
    }
}
