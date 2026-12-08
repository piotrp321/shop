<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Product\Product;
use App\Catalog\Domain\Product\ProductBrand;
use App\Catalog\Domain\Product\ProductCategories;
use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductCreated;
use App\Catalog\Domain\Product\ProductDescription;
use App\Catalog\Domain\Product\ProductId;
use App\Catalog\Domain\Product\ProductImages;
use App\Catalog\Domain\Product\ProductName;
use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Domain\Product\ProductParameters;
use App\Catalog\Domain\Product\ProductStatus;
use App\Catalog\Domain\Product\ProductVariant;
use App\Catalog\Domain\Product\ProductVariants;
use App\Catalog\Domain\Product\ShortDescription;
use App\Catalog\Domain\Product\Slug;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Domain\Product\VariantAxes;
use App\Catalog\Domain\Product\VariantId;
use App\Catalog\Domain\Product\VariantValues;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    public function testCreateRecordsSingleProductCreatedEvent(): void
    {
        $before = new \DateTimeImmutable();
        $product = $this->product();
        $after = new \DateTimeImmutable();

        $events = $product->releaseEvents();

        self::assertCount(1, $events);
        self::assertInstanceOf(ProductCreated::class, $events[0]);
        self::assertSame('11111111-1111-4111-8111-111111111111', $events[0]->productId);
        self::assertGreaterThanOrEqual($before, $events[0]->occurredAt());
        self::assertLessThanOrEqual($after, $events[0]->occurredAt());
        self::assertGreaterThanOrEqual($before, $events[0]->occurredAt);
    }

    public function testEventsAreReleasedOnlyOnce(): void
    {
        $product = $this->product();
        $product->releaseEvents();

        self::assertSame([], $product->releaseEvents());
    }

    public function testCreateExposesGivenState(): void
    {
        $product = $this->product();

        self::assertSame('11111111-1111-4111-8111-111111111111', $product->id()->toString());
        self::assertSame('Shoes', $product->name()->value());
        self::assertSame('shoes', $product->slug()->value());
        self::assertSame('', $product->shortDescription()->value());
        self::assertSame(TaxClassCode::Standard, $product->taxClass());
        self::assertTrue($product->images()->isEmpty());
        self::assertSame('22222222-2222-4222-8222-222222222222', $product->categories()->main()->toString());
        self::assertSame([], $product->variantAxes()->names());
        $variants = $product->variants()->toList();
        self::assertCount(1, $variants);
        self::assertSame('33333333-3333-4333-8333-333333333333', $variants[0]->id()->toString());
        self::assertSame('', $variants[0]->label());
    }

    public function testAProductCreatedWithoutACodeGetsTheCodeOfItsId(): void
    {
        self::assertSame('11111111111141118111111111111111', $this->product()->code()->value());
    }

    public function testAProductKeepsTheCodeItWasCreatedWith(): void
    {
        self::assertSame('BUTY-01', $this->product(ProductCode::optional('buty-01'))->code()->value());
    }

    public function testReconstituteRestoresStateWithoutRecordingEvents(): void
    {
        $product = Product::reconstitute(
            ProductId::fromString('11111111-1111-4111-8111-111111111111'),
            ProductCode::stored('SHOES-1'),
            ProductName::of('Shoes'),
            new Slug('shoes'),
            ShortDescription::of('Light'),
            ProductBrand::stored('Hallen'),
            ProductDescription::stored("Pierwszy.\n\nDrugi."),
            ProductParameters::stored([ProductParameter::stored('Waga', '2 kg')]),
            ProductCategories::create(CategoryId::fromString('22222222-2222-4222-8222-222222222222')),
            TaxClassCode::FreezeDriedMeal,
            ProductImages::fromList([]),
            ProductVariants::create(VariantAxes::fromList(['Kolor']), [
                new ProductVariant(VariantId::fromString('33333333-3333-4333-8333-333333333333'), VariantValues::fromList(['czarny'])),
                new ProductVariant(VariantId::fromString('44444444-4444-4444-8444-444444444444'), VariantValues::fromList(['biały'])),
            ]),
            ProductStatus::Published,
            new \DateTimeImmutable('2026-11-01T10:00:00+00:00'),
            1,
        );

        self::assertSame(['Kolor'], $product->variantAxes()->names());
        self::assertSame(['czarny', 'biały'], array_map(static fn (ProductVariant $v): string => $v->label(), $product->variants()->toList()));
        self::assertSame([], $product->releaseEvents());
        self::assertSame('11111111-1111-4111-8111-111111111111', $product->id()->toString());
        self::assertSame('SHOES-1', $product->code()->value());
        self::assertSame('Shoes', $product->name()->value());
        self::assertSame('shoes', $product->slug()->value());
        self::assertSame('Light', $product->shortDescription()->value());
        self::assertSame('Hallen', $product->brand()->value());
        self::assertSame("Pierwszy.\n\nDrugi.", $product->description()->value());
        self::assertSame('Waga', $product->parameters()->toList()[0]->name());
        self::assertSame(TaxClassCode::FreezeDriedMeal, $product->taxClass());
        self::assertSame('22222222-2222-4222-8222-222222222222', $product->categories()->main()->toString());
    }

    public function testEmptyNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProductName::of('');
    }

    public function testNameOf200CharactersIsAccepted(): void
    {
        self::assertSame(200, mb_strlen(ProductName::of(str_repeat('a', 200))->value()));
    }

    public function testNameOf201CharactersIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProductName::of(str_repeat('a', 201));
    }

    public function testShortDescriptionOf501CharactersIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ShortDescription::of(str_repeat('a', 501));
    }

    public function testShortDescriptionOf500CharactersIsAccepted(): void
    {
        self::assertSame(500, mb_strlen(ShortDescription::of(str_repeat('a', 500))->value()));
    }

    public function testEmptyShortDescriptionIsAccepted(): void
    {
        self::assertSame('', ShortDescription::of('')->value());
    }

    private function product(?ProductCode $code = null): Product
    {
        return Product::create(
            ProductId::fromString('11111111-1111-4111-8111-111111111111'),
            $code,
            ProductName::of('Shoes'),
            new Slug('shoes'),
            ShortDescription::of(''),
            ProductBrand::of(''),
            ProductDescription::of(''),
            ProductParameters::create([]),
            ProductCategories::create(CategoryId::fromString('22222222-2222-4222-8222-222222222222')),
            TaxClassCode::Standard,
            ProductImages::fromList([]),
            ProductVariants::create(VariantAxes::fromList([]), [
                new ProductVariant(VariantId::fromString('33333333-3333-4333-8333-333333333333'), VariantValues::fromList([])),
            ]),
            ProductStatus::Draft,
            new \DateTimeImmutable(),
        );
    }
}
