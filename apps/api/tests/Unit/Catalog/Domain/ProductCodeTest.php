<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Product\ProductCode;
use App\Catalog\Domain\Product\ProductId;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * The code of a product (CSV-TRANSFER, K1, K2): the rule of the SKU (the shared rule is tested once, in VariantCodesTest; here the
 * same cases go through the code of a product), and the code an id gives a product created without one.
 */
final class ProductCodeTest extends TestCase
{
    #[DataProviderExternal(VariantCodesTest::class, 'skusWithEdges')]
    public function testACodeIsTrimmedByTheRuleOfTextsAndWrittenInCapitals(string $value, string $expected): void
    {
        self::assertSame($expected, ProductCode::optional($value)?->value());
    }

    #[DataProviderExternal(VariantCodesTest::class, 'forbiddenAnywhere')]
    public function testACodeRefusesForbiddenCharacters(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ProductCode must not contain forbidden characters.');

        ProductCode::optional($value);
    }

    #[DataProviderExternal(VariantCodesTest::class, 'badSkuFormats')]
    public function testACodeOfAnotherFormatIsRefused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ProductCode must have from 1 to 40 characters');

        ProductCode::optional($value);
    }

    #[DataProviderExternal(VariantCodesTest::class, 'blank')]
    public function testACodeWithoutAVisibleCharacterIsNoCode(string $value): void
    {
        self::assertNull(ProductCode::optional($value));
    }

    public function testTheCodeOfAnIdIsItsThirtyTwoHexadecimalDigitsInCapitals(): void
    {
        $code = ProductCode::ofId(ProductId::fromString('0a1b2c3d-4e5f-4071-8293-a4b5c6d7e8f9'));

        self::assertSame('0A1B2C3D4E5F40718293A4B5C6D7E8F9', $code->value());
        self::assertSame($code->value(), ProductCode::optional($code->value())?->value(), 'the code of an id follows the rule');
        self::assertTrue($code->hasTheFormOfAnId());
    }

    public function testOnlyThirtyTwoHexadecimalDigitsHaveTheFormOfAnId(): void
    {
        self::assertFalse(ProductCode::optional('0A1B2C3D4E5F40718293A4B5C6D7E8F')?->hasTheFormOfAnId(), '31 digits');
        self::assertFalse(ProductCode::optional('0A1B2C3D4E5F40718293A4B5C6D7E8F9A')?->hasTheFormOfAnId(), '33 digits');
        self::assertFalse(ProductCode::optional('0A1B2C3D4E5F40718293A4B5C6D7E8G9')?->hasTheFormOfAnId(), 'a G');
        self::assertFalse(ProductCode::optional('0A1B2C3D-4E5F-4071-8293-A4B5C6D7E8F9')?->hasTheFormOfAnId(), 'dashes');
    }
}
