<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Catalog\Infrastructure\Search\ProductNameOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sort key of a product name (docs/features/admin-queries/spec.md, D11): the hex of the ICU sort key of
 * `und-u-ka-shifted`, then the hex of the UTF-8 bytes of the name, so that names with equal sort keys differ.
 */
final class ProductNameOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function names(): iterable
    {
        yield 'ascii' => ['Kurtka puchowa'];
        yield 'polish characters' => ['Żółć gęślą jaźń'];
        yield 'capitals' => ['TERMOS STALOWY'];
        yield 'punctuation and a space' => ['a.b-c_d e'];
        yield 'digits' => ['Namiot 2 osobowy 10'];
        yield 'one character' => ['x'];
    }

    #[DataProvider('names')]
    public function testTheKeyIsTheHexOfTheIcuSortKeyThenTheHexOfTheNameBytes(string $name): void
    {
        $collator = new \Collator('und-u-ka-shifted');

        self::assertSame(bin2hex((string) $collator->getSortKey($name)).bin2hex($name), ProductNameOrder::of($name));
    }

    #[DataProvider('names')]
    public function testTheKeyIsLowerCaseHexOnly(string $name): void
    {
        self::assertMatchesRegularExpression('/\A(?:[0-9a-f]{2})+\z/', ProductNameOrder::of($name));
    }

    public function testNamesThatDifferOnlyInCaseHaveDifferentKeys(): void
    {
        self::assertNotSame(ProductNameOrder::of('Kurtka'), ProductNameOrder::of('kurtka'));
        self::assertSame(ProductNameOrder::of('Kurtka'), ProductNameOrder::of('Kurtka'));
    }

    public function testAnArbitraryNameWithoutIcuSortKeyStillGetsAKeyFromItsBytes(): void
    {
        // The tie-break after the ICU key keeps two names whose ICU keys are equal apart (here only the order of the two
        // is checked: the key is a function of the name alone).
        self::assertNotSame(ProductNameOrder::of("a\u{200B}b"), ProductNameOrder::of('ab'));
    }
}
