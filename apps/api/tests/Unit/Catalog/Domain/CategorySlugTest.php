<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Category\CategorySlug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CategorySlugTest extends TestCase
{
    #[DataProvider('validSlugs')]
    public function testValidSlugIsAccepted(string $slug): void
    {
        self::assertSame($slug, new CategorySlug($slug)->value());
    }

    /** @return iterable<string, array{string}> */
    public static function validSlugs(): iterable
    {
        yield 'one character' => ['a'];
        yield 'words with single dashes' => ['kaski-i-ochraniacze'];
        yield 'letters and digits' => ['2-osobowe'];
        yield '60 characters' => [str_repeat('a', 60)];
        yield 'uuid' => ['00000000-0000-4000-8000-000000000001'];
    }

    #[DataProvider('invalidSlugs')]
    public function testInvalidSlugIsRejected(string $slug): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CategorySlug($slug);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSlugs(): iterable
    {
        yield 'empty' => [''];
        yield 'one digit' => ['7'];
        yield 'digits only (the number of a page)' => ['2026'];
        yield '61 characters' => [str_repeat('a', 61)];
        yield 'uppercase' => ['Buty'];
        yield 'polish letter' => ['żywność'];
        yield 'leading dash' => ['-buty'];
        yield 'trailing dash' => ['buty-'];
        yield 'double dash' => ['buty--szosowe'];
        yield 'space' => ['buty szosowe'];
        yield 'slash' => ['bieganie/buty'];
        yield 'underscore' => ['buty_szosowe'];
        yield 'trailing newline' => ["buty\n"];
    }

    #[DataProvider('slugsReservedAtRoot')]
    public function testAddressesOfTheStoreAreReservedAtTheRoot(string $slug, bool $reserved): void
    {
        self::assertSame($reserved, new CategorySlug($slug)->isReservedAtRoot());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function slugsReservedAtRoot(): iterable
    {
        yield 'search' => ['szukaj', true];
        yield 'account' => ['konto', true];
        yield 'information page' => ['zwroty-i-reklamacje', true];
        yield 'favourites page' => ['ulubione', true];
        yield 'contact' => ['kontakt', true];
        yield 'product address' => ['p123-buty', true];
        yield 'product address without a slug' => ['p7', true];
        yield 'p and a word' => ['p-buty', false];
        yield 'word starting with p' => ['plecaki', false];
        yield 'p, digits and a letter' => ['p1x', false];
        yield 'longer than a route' => ['konto-premium', false];
    }

    public function testSlugsWithTheSameValueAreEqual(): void
    {
        self::assertTrue(new CategorySlug('buty')->equals(new CategorySlug('buty')));
        self::assertFalse(new CategorySlug('buty')->equals(new CategorySlug('namioty')));
    }
}
