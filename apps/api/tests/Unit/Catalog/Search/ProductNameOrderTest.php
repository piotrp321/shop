<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Catalog\Infrastructure\Search\ProductNameOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sort key of a product name (docs/features/admin-queries/spec.md, D11): the hex of the ICU sort key of
 * `und-u-ka-shifted`, the separator `00` (the terminator that ICU keys have and PHP cuts off), then the hex of the UTF-8
 * bytes of the name, so that names with equal sort keys differ and the bytes of the name never meet a longer key.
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

        self::assertSame(bin2hex((string) $collator->getSortKey($name)).'00'.bin2hex($name), ProductNameOrder::of($name));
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

    public function testTheKeyOfOneNameThatIsAPrefixOfTheKeyOfAnotherDoesNotLetTheBytesOfTheNameDecide(): void
    {
        // PHP cuts the terminating NUL off the ICU key, so the key of a name can be a proper prefix of the key of another
        // name (the difference at the last level). The name that sorts first must stay first whatever its bytes are:
        // without the separator the hex of "Z" (5a) would be compared with the rest of the longer key (05 ...).
        $short = "\x2b\x01";
        $long = "\x2b\x01\x05\x01";

        self::assertLessThan(0, strcmp(ProductNameOrder::compose($short, 'Z'), ProductNameOrder::compose($long, 'a')));
        self::assertLessThan(0, strcmp(ProductNameOrder::compose($short, "\u{10FFFF}"), ProductNameOrder::compose($long, 'a')));
    }

    public function testTheOrderOfTheKeysIsTheOrderOfTheCollatorThenTheBytesOfTheNames(): void
    {
        $names = ['a', 'A', 'ab', 'aB', 'Ab', 'AB', 'a b', 'a-b', 'ab ', 'ae', 'æ', 'Æ', 'é', 'e', 'E', 'É', 'ß', 'ss', 'SS', 'Å', 'å', 'ą', 'Ą', 'z', 'Ż', 'ż', '1', '10', '2', '日本', '漢字', "a\u{200B}b", 'Żółć', 'zolc'];
        $collator = new \Collator('und-u-ka-shifted');

        foreach ($names as $left) {
            foreach ($names as $right) {
                $expected = $collator->compare($left, $right);
                if (0 === $expected) {
                    $expected = strcmp($left, $right);
                }
                self::assertSame($expected <=> 0, strcmp(ProductNameOrder::of($left), ProductNameOrder::of($right)) <=> 0, json_encode([$left, $right], \JSON_UNESCAPED_UNICODE) ?: '');
            }
        }
    }

    public function testAnArbitraryNameWithoutIcuSortKeyStillGetsAKeyFromItsBytes(): void
    {
        // The tie-break after the ICU key keeps two names whose ICU keys are equal apart (here only the order of the two
        // is checked: the key is a function of the name alone).
        self::assertNotSame(ProductNameOrder::of("a\u{200B}b"), ProductNameOrder::of('ab'));
    }
}
