<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory\Demo;

use App\Inventory\Application\Demo\DemoStockList;
use App\Inventory\Application\Demo\DemoWarehouse;
use App\Inventory\Domain\Warehouse\Warehouse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemoStockListTest extends TestCase
{
    private const string KRAKOW = '0193a000-0000-7000-8000-000000000002';
    private const string GDANSK = '0193a000-0000-7000-8000-000000000003';

    public function testFirstMatchingPatternInFileOrderWins(): void
    {
        $list = new DemoStockList([
            ['pattern' => 'kajak-*-zielony', 'quantity' => 0],
            ['pattern' => 'kajak-*', 'quantity' => 30],
        ]);

        self::assertSame(0, $list->quantityFor('kajak-vilmar-rzeka-2-zielony'));
        self::assertSame(30, $list->quantityFor('kajak-vilmar-rzeka-2-pomaranczowy'));
    }

    public function testPatternMatchesTheWholeSlug(): void
    {
        $list = new DemoStockList([['pattern' => 'kask-*-czarny', 'quantity' => 25]]);

        self::assertSame(25, $list->quantityFor('kask-rowerowy-zolvia-wiatr-czarny'));
        self::assertNull($list->quantityFor('kask-rowerowy-zolvia-wiatr-czarny-mat'));
        self::assertNull($list->quantityFor('duzy-kask-rowerowy-czarny'));
    }

    /**
     * The key of a variant is `<product slug>/<label slug>`: `*` runs over the slash, and a pattern may name the
     * variant part.
     */
    public function testPatternMatchesTheVariantKeyAndTheWildcardRunsOverTheSlash(): void
    {
        $list = new DemoStockList([
            ['pattern' => 'kajak-*/zielony', 'quantity' => 0],
            ['pattern' => 'kajak-*-rzeka-1-zielony/standard', 'quantity' => 3],
            ['pattern' => 'kajak-*', 'quantity' => 30],
        ]);

        self::assertSame(0, $list->quantityFor('kajak-turystyczny-vilmar-rzeka-2/zielony'));
        self::assertSame(3, $list->quantityFor('kajak-turystyczny-dravik-rzeka-1-zielony/standard'));
        self::assertSame(30, $list->quantityFor('kajak-turystyczny-vilmar-rzeka-2/pomaranczowy'));
        self::assertNull(new DemoStockList([['pattern' => 'kajak-*-zielony', 'quantity' => 0]])->quantityFor('kajak-turystyczny-dravik-rzeka-1-zielony/standard'));
    }

    public function testSlugWithoutMatchingPatternHasNoQuantity(): void
    {
        $list = new DemoStockList([['pattern' => 'mapa-*', 'quantity' => 25]]);

        self::assertNull($list->quantityFor('namiot-turystyczny-norvane-biwak-2-zielony'));
    }

    public function testZeroIsAQuantityNotAMissingOne(): void
    {
        $list = new DemoStockList([['pattern' => 'mapa-*', 'quantity' => 0]]);

        self::assertSame(0, $list->quantityFor('mapa-turystyczna'));
    }

    public function testWildcardDoesNotTreatOtherCharactersAsRegex(): void
    {
        $list = new DemoStockList([['pattern' => 'a-*-b', 'quantity' => 10]]);

        self::assertNull($list->quantityFor('a-b'));
        self::assertSame(10, $list->quantityFor('a--b'));
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRuleIsRejected(string $pattern, int $quantity, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DemoStockList([['pattern' => 'mapa-*', 'quantity' => 25], ['pattern' => $pattern, 'quantity' => $quantity]]);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function invalidRules(): iterable
    {
        yield 'negative quantity' => ['namiot-*', -1, 'namiot-*'];
        yield 'quantity above the receipt maximum' => ['namiot-*', 100_001, 'namiot-*'];
        yield 'match-all pattern' => ['*', 10, 'letter or digit'];
        yield 'only wildcards and dashes' => ['*-*', 10, 'letter or digit'];
        yield 'upper case' => ['Namiot-*', 10, 'Namiot-*'];
        yield 'regex characters' => ['namiot-.+', 10, 'namiot-.+'];
        yield 'only wildcards, dashes and slashes' => ['*/*', 10, 'letter or digit'];
        yield 'backslash' => ['namiot-*\\standard', 10, 'namiot-*\\standard'];
        yield 'empty' => ['', 10, 'letter or digit'];
    }

    public function testTheMaximumReceiptIsAccepted(): void
    {
        self::assertSame(100_000, new DemoStockList([['pattern' => 'mapa-*', 'quantity' => 100_000]])->quantityFor('mapa-a'));
    }

    public function testEmptyListIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DemoStockList([]);
    }

    public function testANumberIsTheStockOfTheMainWarehouseAndAMappingSplitsItByWarehouseCode(): void
    {
        $list = new DemoStockList([
            ['pattern' => 'plecak-*', 'quantity' => ['GLOWNY' => 30, 'krakow' => 18]],
            ['pattern' => 'spiwor-*', 'quantity' => ['GDANSK' => 36]],
            ['pattern' => 'mapa-*', 'quantity' => 25],
        ], [self::krakow(), self::gdansk()]);

        self::assertSame([Warehouse::MAIN_ID => 30, self::KRAKOW => 18], $list->unitsFor('plecak-a'));
        self::assertSame(48, $list->quantityFor('plecak-a'));
        self::assertSame([self::GDANSK => 36], $list->unitsFor('spiwor-a'));
        self::assertSame([Warehouse::MAIN_ID => 25], $list->unitsFor('mapa-a'));
        self::assertNull($list->unitsFor('namiot-a'));
        self::assertEquals([self::krakow(), self::gdansk()], $list->warehouses());
    }

    /**
     * @return iterable<string, array{int|array<string, int>, list<DemoWarehouse>, string}>
     */
    public static function invalidWarehouseStocks(): iterable
    {
        yield 'a warehouse the file does not declare' => [['POZNAN' => 3], [], 'POZNAN'];
        yield 'no warehouse' => [[], [], 'namiot-*'];
        yield 'units above the receipt maximum in a warehouse' => [['GLOWNY' => 100_001], [], 'namiot-*'];
        yield 'negative units in a warehouse' => [['GLOWNY' => -1], [], 'namiot-*'];
        yield 'a declared warehouse with the code of the main one' => [1, [new DemoWarehouse(self::KRAKOW, 'glowny', 'Kraków', 2)], 'glowny'];
        yield 'a declared warehouse with the id of the main one' => [1, [new DemoWarehouse(Warehouse::MAIN_ID, 'KRAKOW', 'Kraków', 2)], Warehouse::MAIN_ID];
        yield 'two declared warehouses with one code' => [1, [self::krakow(), new DemoWarehouse(self::GDANSK, 'Krakow', 'Kraków 2', 3)], 'Krakow'];
    }

    /**
     * @param int|array<string, int> $quantity
     * @param list<DemoWarehouse>    $warehouses
     */
    #[DataProvider('invalidWarehouseStocks')]
    public function testAnInvalidStockInWarehousesIsRejected(int|array $quantity, array $warehouses, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DemoStockList([['pattern' => 'namiot-*', 'quantity' => $quantity]], $warehouses);
    }

    private static function krakow(): DemoWarehouse
    {
        return new DemoWarehouse(self::KRAKOW, 'KRAKOW', 'Magazyn Kraków', 2);
    }

    private static function gdansk(): DemoWarehouse
    {
        return new DemoWarehouse(self::GDANSK, 'GDANSK', 'Magazyn Gdańsk', 3);
    }
}
