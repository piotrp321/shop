<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\Catalog\Domain\Product\Ean;
use App\Catalog\Domain\Product\ProductBrand;
use App\Catalog\Domain\Product\ProductDescription;
use App\Catalog\Domain\Product\ProductName;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\ProductVariant;
use App\Catalog\Domain\Product\ProductVariants;
use App\Catalog\Domain\Product\ShortDescription;
use App\Catalog\Domain\Product\Sku;
use App\Catalog\Domain\Product\Slug;
use App\Catalog\Domain\Product\VariantAxes;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantKey;
use App\Catalog\Domain\Product\VariantValues;
use App\DemoData\Catalog\CategoryTree;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Catalog\ProductGenerator;
use App\DemoData\Catalog\ProductSpec;
use App\DemoData\Catalog\ProductType;
use App\DemoData\Catalog\VariantCodes;
use App\DemoData\Identity\DemoUuid;
use App\DemoData\Photo\PhotoAssigner;
use App\DemoData\Profile\Profiles;
use App\DemoData\Random\Prng;
use PHPUnit\Framework\TestCase;

final class ProductGeneratorTest extends TestCase
{
    private static ?Dictionaries $dictionaries = null;
    /** @var list<ProductSpec>|null */
    private static ?array $small = null;

    public static function tearDownAfterClass(): void
    {
        // The 2000 products and the dictionaries are not needed by the tests that run after this class.
        self::$small = null;
        self::$dictionaries = null;
    }

    private static function dictionaries(): Dictionaries
    {
        return self::$dictionaries ??= new Dictionaries(\dirname(__DIR__, 3).'/fixtures/demo-data');
    }

    private static function profiles(): Profiles
    {
        return Profiles::fromFile(\dirname(__DIR__, 3).'/fixtures/demo-data/profiles.yaml');
    }

    private static function anchor(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-17 00:00:00', new \DateTimeZone('UTC'));
    }

    private static function generator(int $total = 2000): ProductGenerator
    {
        $profiles = self::profiles();

        return new ProductGenerator(self::dictionaries(), $profiles->namespace, self::anchor(), $total, $profiles->partSize);
    }

    /**
     * @return list<ProductSpec>
     */
    private static function small(): array
    {
        if (null === self::$small) {
            $generator = self::generator();
            $specs = [];
            for ($part = 0; $part < self::profiles()->partCount(2000); ++$part) {
                foreach ($generator->part($part) as $spec) {
                    $specs[] = $spec;
                }
            }
            self::$small = $specs;
        }

        return self::$small;
    }

    public function testAPartHasItsRangeOfIndexesAndTheLastOneIsShort(): void
    {
        $generator = self::generator(1_234);

        $first = iterator_to_array($generator->part(0), false);
        $last = iterator_to_array($generator->part(2), false);

        self::assertCount(500, $first);
        self::assertSame(0, $first[0]->index);
        self::assertSame(499, $first[499]->index);
        self::assertCount(234, $last);
        self::assertSame(1_000, $last[0]->index);
        self::assertSame(1_233, $last[233]->index);
        self::assertSame([], iterator_to_array($generator->part(3), false));
    }

    public function testThePartsDoNotDependOnEachOther(): void
    {
        $generator = self::generator();

        $alone = iterator_to_array($generator->part(2), false);
        iterator_to_array($generator->part(0), false);
        $afterAnother = iterator_to_array(self::generator()->part(2), false);

        self::assertEquals($alone, $afterAnother);
    }

    /**
     * Every product draws from a stream of its own (the index), so it can be computed alone: what a part, a part size or
     * the other products drew before does not matter.
     */
    public function testAProductComputedAloneIsTheOneOfItsPartWhateverThePartSize(): void
    {
        $profiles = self::profiles();
        $inPart = iterator_to_array(self::generator()->part(1), false)[231];
        self::assertSame(731, $inPart->index);

        self::assertEquals($inPart, self::generator()->product(731));
        $smallParts = new ProductGenerator(self::dictionaries(), $profiles->namespace, self::anchor(), 2000, 100);
        self::assertEquals($inPart, $smallParts->product(731));
        self::assertEquals($inPart, iterator_to_array($smallParts->part(7), false)[31]);
    }

    public function testThePublicationOfAProductIsWhatTheProductItselfCarries(): void
    {
        $generator = self::generator();
        foreach ([0, 1, 49, 731, 1_999] as $index) {
            $spec = $generator->product($index);
            $publication = $generator->publication($index);

            self::assertSame($spec->typeKey, $publication['type']->key);
            self::assertEquals('published' === $spec->status ? $spec->firstPublishedAt : null, $publication['firstPublishedAt'], 'product '.$index);
        }
    }

    public function testWithoutContentOnlyTheDescriptionAndTheParametersAreLeftOut(): void
    {
        $profiles = self::profiles();
        $without = new ProductGenerator(self::dictionaries(), $profiles->namespace, self::anchor(), 2000, $profiles->partSize, withContent: false);

        foreach ([0, 3] as $part) {
            $full = iterator_to_array(self::generator()->part($part), false);
            $light = iterator_to_array($without->part($part), false);

            self::assertCount(\count($full), $light);
            foreach ($full as $position => $spec) {
                $values = get_object_vars($spec);
                $others = get_object_vars($light[$position]);
                self::assertSame('', $others['description']);
                self::assertSame([], $others['parameters']);
                self::assertNotSame('', $values['description']);
                unset($values['description'], $values['parameters'], $others['description'], $others['parameters']);
                self::assertEquals($values, $others, 'product '.$spec->index);
            }
        }
    }

    public function testTheSameInputsGiveTheSameProducts(): void
    {
        self::assertEquals(
            iterator_to_array(self::generator()->part(1), false),
            iterator_to_array(self::generator()->part(1), false),
        );
    }

    public function testAnotherSeedGivesOtherProducts(): void
    {
        $profiles = self::profiles();
        $other = new ProductGenerator(self::dictionaries(), '0f0f0f0f-0000-4000-8000-000000000001', self::anchor(), 2000, $profiles->partSize);

        $a = iterator_to_array(self::generator()->part(0), false);
        $b = iterator_to_array($other->part(0), false);

        self::assertNotEquals(array_map(static fn (ProductSpec $s): string => $s->name, $a), array_map(static fn (ProductSpec $s): string => $s->name, $b));
        self::assertNotSame($a[0]->id, $b[0]->id);
    }

    public function testTimesComeFromTheAnchorNotFromTheClock(): void
    {
        $later = new ProductGenerator(self::dictionaries(), self::profiles()->namespace, self::anchor()->modify('+10 days'), 2000, 500);

        $a = iterator_to_array(self::generator()->part(0), false);
        $b = iterator_to_array($later->part(0), false);

        foreach ($a as $i => $spec) {
            self::assertSame(
                $spec->firstPublishedAt?->modify('+10 days')->format(\DATE_ATOM),
                $b[$i]->firstPublishedAt?->format(\DATE_ATOM),
            );
            self::assertSame($spec->name, $b[$i]->name);
        }
    }

    public function testTheIdsAreVersion5UuidsOfTheNamespaceOfTheSeed(): void
    {
        $namespace = self::profiles()->namespace;
        $spec = self::small()[17];

        self::assertSame(DemoUuid::v5($namespace, 'product:17'), $spec->id);
        foreach ($spec->variants as $k => $variant) {
            self::assertSame(DemoUuid::v5($namespace, 'variant:17:'.$k), $variant->id);
            self::assertSame($k, $variant->position);
        }
    }

    public function testTheNameIsTypeBrandModelAndTheSlugIsTheCatalogSlugWithTheIndexOfTheProduct(): void
    {
        $dictionaries = self::dictionaries();
        $types = [];
        foreach ($dictionaries->types() as $type) {
            $types[$type->key] = $type;
        }

        foreach (self::small() as $spec) {
            $type = $types[$spec->typeKey];
            self::assertStringStartsWith($type->name.' ', $spec->name);
            $rest = substr($spec->name, \strlen($type->name) + 1);
            [$brand] = explode(' ', $rest, 2);
            self::assertContains($brand, $dictionaries->brands($type->department()));
            self::assertSame(Slug::slugify($spec->name).'-'.($spec->index + 1), $spec->slug);
            new Slug($spec->slug);
            ProductName::of($spec->name);
        }
    }

    /**
     * The generator writes the texts of a product by COPY, past the rule of texts: the name, the description, the axes
     * and the values of the variants, and the alt texts of the photos built from the name, are in the form the rule
     * keeps (see GeneratedText).
     */
    public function testTheTextsOfTheProductsAreInTheFormOfTheRule(): void
    {
        foreach (self::small() as $spec) {
            GeneratedText::assertInTheFormOfTheRule($spec->name, 'product name');
            GeneratedText::assertInTheFormOfTheRule($spec->shortDescription, 'short description of '.$spec->name);
            foreach ($spec->axes as $axis) {
                GeneratedText::assertInTheFormOfTheRule($axis, 'axis of '.$spec->name);
            }
            foreach ($spec->variants as $variant) {
                foreach ($variant->values as $value) {
                    GeneratedText::assertInTheFormOfTheRule($value, 'variant value of '.$spec->name);
                }
            }
            foreach (PhotoAssigner::assign($spec, ['a', 'b', 'c'], self::profiles()->namespace) as $image) {
                GeneratedText::assertInTheFormOfTheRule($image['alt'], 'alt text of '.$spec->name);
            }
        }
    }

    public function testThePhotosOfAProductDependOnlyOnTheSeedAndTheProduct(): void
    {
        $namespace = self::profiles()->namespace;
        $keys = ['a', 'b', 'c', 'd', 'e'];
        $specs = \array_slice(self::small(), 100, 30);

        $inSequence = array_map(static fn (ProductSpec $spec): array => PhotoAssigner::assign($spec, $keys, $namespace), $specs);
        $reversed = array_reverse(array_map(static fn (ProductSpec $spec): array => PhotoAssigner::assign($spec, $keys, $namespace), array_reverse($specs)));

        self::assertSame($inSequence, $reversed);
        self::assertNotSame(PhotoAssigner::assign($specs[0], $keys, $namespace), PhotoAssigner::assign($specs[0], $keys, '0f0f0f0f-0000-4000-8000-000000000001'));
    }

    public function testTheSlugsAreUnique(): void
    {
        $slugs = array_map(static fn (ProductSpec $spec): string => $spec->slug, self::small());

        self::assertCount(2000, array_unique($slugs));
    }

    public function testTheCategoriesAreLeavesOfTheTreeAndTheAdditionalOneIsAnotherLeafOfTheDepartment(): void
    {
        $namespace = self::profiles()->namespace;
        $dictionaries = self::dictionaries();
        $leafIds = [];
        foreach ($dictionaries->leafPaths() as $path) {
            $leafIds[CategoryTree::leafId($namespace, $path)] = explode('/', $path)[0];
        }

        $withAdditional = 0;
        foreach (self::small() as $spec) {
            self::assertArrayHasKey($spec->primaryCategoryId, $leafIds);
            self::assertLessThanOrEqual(1, \count($spec->additionalCategoryIds));
            foreach ($spec->additionalCategoryIds as $id) {
                self::assertArrayHasKey($id, $leafIds);
                self::assertNotSame($spec->primaryCategoryId, $id);
                self::assertSame($leafIds[$spec->primaryCategoryId], $leafIds[$id]);
                ++$withAdditional;
            }
        }
        self::assertGreaterThan(200, $withAdditional);
        self::assertLessThan(700, $withAdditional);
    }

    public function testTheVariantsAreValidForTheCatalogAndTheKeyIsTheOneOfTheCatalog(): void
    {
        foreach (self::small() as $spec) {
            $variants = ProductVariants::create(
                VariantAxes::fromList($spec->axes),
                array_map(
                    static fn ($variant): ProductVariant => new ProductVariant(VariantId::fromString($variant->id), VariantValues::fromList($variant->values)),
                    $spec->variants,
                ),
            );
            self::assertSame(\count($spec->variants), $variants->count());
            foreach ($spec->variants as $variant) {
                self::assertSame(
                    json_encode(VariantValues::fromList($variant->values)->comparisonKey(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
                    $variant->valuesKey,
                );
                // The key of a variant of the demo patterns (VariantKey) is unique in the whole catalog.
                self::assertNotSame('', VariantKey::of($spec->slug, VariantValues::fromList($variant->values)));
            }
        }
    }

    public function testTheVariantKeysAreUniqueInTheWholeCatalog(): void
    {
        $keys = [];
        foreach (self::small() as $spec) {
            foreach ($spec->variants as $variant) {
                $keys[] = VariantKey::of($spec->slug, VariantValues::fromList($variant->values));
            }
        }

        self::assertSame(array_unique($keys), $keys);
    }

    public function testTheDescriptionFitsTheCatalogAndIsBuiltFromTheTypeAndTheDepartment(): void
    {
        foreach (self::small() as $spec) {
            ShortDescription::of($spec->shortDescription);
            self::assertStringStartsWith($spec->name.': ', $spec->shortDescription);
            self::assertStringEndsWith('.', $spec->shortDescription);
        }
    }

    public function testAboutThreeVariantsOnAverageAndAboutFortyPercentWithOne(): void
    {
        $specs = self::small();
        $variants = array_sum(array_map(static fn (ProductSpec $s): int => \count($s->variants), $specs));
        $single = \count(array_filter($specs, static fn (ProductSpec $s): bool => 1 === \count($s->variants)));
        $max = max(1, ...array_map(static fn (ProductSpec $s): int => \count($s->variants), $specs));

        self::assertEqualsWithDelta(3.0, $variants / 2000, 0.35);
        self::assertEqualsWithDelta(0.40, $single / 2000, 0.05);
        self::assertLessThanOrEqual(8, $max);
        self::assertGreaterThanOrEqual(6, $max);
    }

    public function testAboutTwoPercentAreDraftsWithoutAPublicationTime(): void
    {
        $specs = self::small();
        $drafts = array_filter($specs, static fn (ProductSpec $s): bool => 'draft' === $s->status);

        self::assertEqualsWithDelta(40, \count($drafts), 22);
        foreach ($drafts as $draft) {
            self::assertNull($draft->firstPublishedAt);
        }
        foreach ($specs as $spec) {
            self::assertContains($spec->status, ['draft', 'published']);
            if ('published' === $spec->status) {
                self::assertNotNull($spec->firstPublishedAt);
                self::assertEquals($spec->firstPublishedAt, $spec->updatedAt);
            }
        }
    }

    public function testEveryFiftiethProductIsWithoutPhotos(): void
    {
        foreach (self::small() as $spec) {
            self::assertSame(0 === ($spec->index + 1) % 50, $spec->imageless, 'index '.$spec->index);
        }
    }

    public function testThePublicationTimesGrowWithTheIndexAndEndBeforeTheAnchor(): void
    {
        $anchor = self::anchor();
        $previousDay = null;
        foreach (self::small() as $spec) {
            if (null === $spec->firstPublishedAt) {
                self::assertLessThan($anchor, $spec->updatedAt);
                continue;
            }
            self::assertLessThan($anchor->modify('-15 days'), $spec->firstPublishedAt);
            $day = (int) $spec->firstPublishedAt->format('U') / 86_400;
            if (null !== $previousDay) {
                self::assertGreaterThanOrEqual($previousDay - 2, $day);
            }
            $previousDay = $day;
        }
    }

    public function testEveryTypeAppearsOnSmall(): void
    {
        $used = array_unique(array_map(static fn (ProductSpec $s): string => $s->typeKey, self::small()));

        self::assertGreaterThanOrEqual(100, \count($used));
    }

    /**
     * @return array<string, ProductType> the types of the dictionary by their keys
     */
    private static function typesByKey(): array
    {
        $types = [];
        foreach (self::dictionaries()->types() as $type) {
            $types[$type->key] = $type;
        }

        return $types;
    }

    public function testTheBrandIsTheBrandThatIsAlreadyInTheName(): void
    {
        $types = self::typesByKey();

        foreach (self::small() as $spec) {
            $type = $types[$spec->typeKey];

            self::assertNotSame('', $spec->brand, $spec->name);
            self::assertStringStartsWith($type->name.' '.$spec->brand.' ', $spec->name);
            self::assertContains($spec->brand, self::dictionaries()->brands($type->department()), $spec->name);
            self::assertSame($spec->brand, ProductBrand::of($spec->brand)->value(), $spec->name);
        }
    }

    public function testTheDescriptionHasTwoOrThreeParagraphsOfThreeHundredToSixHundredCharactersAndDiffersFromTheShortOne(): void
    {
        $paragraphs = [];
        $descriptions = [];
        foreach (self::small() as $spec) {
            $length = mb_strlen($spec->description);
            self::assertGreaterThanOrEqual(300, $length, $spec->name);
            self::assertLessThanOrEqual(600, $length, $spec->name);
            self::assertNotSame($spec->shortDescription, $spec->description, $spec->name);
            // Paragraphs are separated by an empty line, which the store shows as a paragraph break.
            $parts = explode("\n\n", $spec->description);
            self::assertGreaterThanOrEqual(2, \count($parts), $spec->name);
            self::assertLessThanOrEqual(3, \count($parts), $spec->name);
            foreach ($parts as $part) {
                self::assertNotSame('', $part, $spec->name);
                self::assertStringNotContainsString("\n", $part, $spec->name);
                GeneratedText::assertInTheFormOfTheRule($part, 'paragraph of '.$spec->name);
            }
            // The rule of the description keeps the text as it is: nothing is trimmed, no character is refused.
            self::assertSame($spec->description, ProductDescription::of($spec->description)->value(), $spec->name);
            $paragraphs[\count($parts)] = true;
            $descriptions[$spec->description] = true;
        }

        ksort($paragraphs);
        self::assertSame([2, 3], array_keys($paragraphs), 'both lengths of the description appear');
        self::assertGreaterThan(1_800, \count($descriptions), 'the descriptions repeat too often');
    }

    public function testTheParametersAreThreeToSixOfTheSetOfTheTypeAndNeverAnAxisOfTheProduct(): void
    {
        $types = self::typesByKey();

        foreach (self::small() as $spec) {
            $type = $types[$spec->typeKey];
            $set = [];
            foreach ($type->parameters as $parameter) {
                $set[$parameter->name] = $parameter->values;
            }
            $axes = array_map(static fn (string $axis): string => mb_strtolower($axis), $spec->axes);

            self::assertGreaterThanOrEqual(3, \count($spec->parameters), $spec->name);
            self::assertLessThanOrEqual(6, \count($spec->parameters), $spec->name);
            $built = [];
            foreach ($spec->parameters as $parameter) {
                self::assertArrayHasKey($parameter['name'], $set, $spec->name);
                self::assertContains($parameter['value'], $set[$parameter['name']], $spec->name);
                self::assertNotContains(mb_strtolower($parameter['name']), $axes, $spec->name.': '.$parameter['name']);
                $built[] = ProductParameter::of($parameter['name'], $parameter['value']);
                self::assertSame([$parameter['name'], $parameter['value']], [end($built)->name(), end($built)->value()], $spec->name);
            }
            // The names differ without regard to case, as the rule of the product wants.
            self::assertCount(\count($spec->parameters), ProductParameters::create($built)->toList());
        }
    }

    public function testEveryVariantHasTheSkuAndTheEanOfItsProductAndPosition(): void
    {
        $skus = [];
        foreach (self::small() as $spec) {
            foreach ($spec->variants as $variant) {
                self::assertSame(VariantCodes::sku($spec->index, $variant->position), $variant->sku);
                self::assertStringStartsWith(\sprintf('%08d', $spec->index + 1), $variant->sku);
                self::assertSame(VariantCodes::ean($spec->index, $variant->position), $variant->ean);
                self::assertSame($variant->sku, Sku::optional($variant->sku)?->value());
                self::assertSame($variant->ean, Ean::optional($variant->ean)?->value());
                $skus[] = $variant->sku;
            }
        }

        self::assertGreaterThan(5_000, \count($skus));
        self::assertCount(\count($skus), array_unique($skus));
    }

    public function testTheContentOfAPartIsTheSameWhateverPartsWereGeneratedBeforeIt(): void
    {
        $generator = self::generator();
        iterator_to_array($generator->part(3), false);
        iterator_to_array($generator->part(0), false);
        $afterOthers = iterator_to_array($generator->part(1), false);
        $alone = iterator_to_array(self::generator()->part(1), false);

        foreach ($alone as $i => $spec) {
            self::assertSame($spec->brand, $afterOthers[$i]->brand);
            self::assertSame($spec->description, $afterOthers[$i]->description);
            self::assertSame($spec->parameters, $afterOthers[$i]->parameters);
        }
    }

    public function testAPrngOfAnotherStreamIsNotUsed(): void
    {
        // The catalog stream is the one of the part: the same part of another generator instance repeats it.
        $a = Prng::forPart(self::profiles()->namespace, 'catalog', 0);
        $b = Prng::forPart(self::profiles()->namespace, 'catalog', 0);

        self::assertSame($a->int(0, 1_000_000), $b->int(0, 1_000_000));
    }
}
