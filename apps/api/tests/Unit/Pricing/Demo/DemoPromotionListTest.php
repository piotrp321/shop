<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Demo;

use App\Pricing\Application\Demo\DemoPromotion;
use App\Pricing\Application\Demo\DemoPromotionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemoPromotionListTest extends TestCase
{
    public function testAPromotionMatchesTheKeysOfAnyOfItsPatterns(): void
    {
        $list = new DemoPromotionList([
            ['name' => 'Namioty', 'percentOff' => 20, 'days' => 30, 'patterns' => ['namiot-*', 'tipi-*/standard']],
        ]);

        [$promotion] = $list->promotions();

        self::assertSame('Namioty', $promotion->name);
        self::assertSame(['percent', 20], [$promotion->benefitKind, $promotion->benefitValue]);
        self::assertSame(30, $promotion->days);
        self::assertTrue($promotion->matches('namiot-turystyczny-norvane-biwak-2-zielony/standard'));
        self::assertTrue($promotion->matches('tipi-a/standard'));
        self::assertFalse($promotion->matches('tipi-a/czerwone'), 'the whole key has to match');
        self::assertFalse($promotion->matches('hantle-regulowane-lumora-para-10/standard'));
    }

    /**
     * @param list<string> $patterns
     */
    #[DataProvider('invalidPromotions')]
    public function testAnInvalidPromotionIsRejected(string $name, int $percentOff, int $days, array $patterns, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new DemoPromotionList([['name' => $name, 'percentOff' => $percentOff, 'days' => $days, 'patterns' => $patterns]]);
    }

    /** @return iterable<string, array{string, int, int, list<string>, string}> */
    public static function invalidPromotions(): iterable
    {
        yield 'blank name' => ['  ', 20, 30, ['namiot-*'], 'name'];
        yield 'name of U+200B only' => ["\u{200B}", 20, 30, ['namiot-*'], 'name'];
        yield 'name with U+2028' => ["Namioty\u{2028}tanio", 20, 30, ['namiot-*'], 'name'];
        yield 'name above the limit once trimmed' => ["\u{200B}".str_repeat('a', 101), 20, 30, ['namiot-*'], 'name'];
        yield 'name above the limit' => [str_repeat('a', 101), 20, 30, ['namiot-*'], 'name'];
        yield 'percent zero' => ['Namioty', 0, 30, ['namiot-*'], 'Namioty'];
        yield 'percent above the maximum' => ['Namioty', 91, 30, ['namiot-*'], 'Namioty'];
        yield 'zero days' => ['Namioty', 20, 0, ['namiot-*'], 'days'];
        yield 'more days than a promotion may last' => ['Namioty', 20, 91, ['namiot-*'], 'days'];
        yield 'no patterns' => ['Namioty', 20, 30, [], 'pattern'];
        yield 'match-all pattern' => ['Namioty', 20, 30, ['*'], 'letter or digit'];
        yield 'upper case pattern' => ['Namioty', 20, 30, ['Namiot-*'], 'Namiot-*'];
    }

    /**
     * The name is the one the domain keeps: trimmed by the rule of texts, not only of ASCII white space, and within the
     * limit counted after the trimming; a joiner of an emoji stays.
     */
    public function testANameIsTheOneThePromotionKeeps(): void
    {
        $list = new DemoPromotionList([
            ['name' => " \u{200B}\u{A0}Namioty\u{FEFF} ", 'percentOff' => 20, 'days' => 30, 'patterns' => ['namiot-*']],
            ['name' => "\u{FEFF}".str_repeat('a', 100), 'percentOff' => 20, 'days' => 30, 'patterns' => ['kajak-*']],
            ['name' => "Zestaw 👨\u{200D}👩", 'percentOff' => 20, 'days' => 30, 'patterns' => ['zestaw-*']],
        ]);

        self::assertSame(['Namioty', str_repeat('a', 100), "Zestaw 👨\u{200D}👩"], array_map(static fn (DemoPromotion $promotion): string => $promotion->name, $list->promotions()));
    }

    public function testEmptyListIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DemoPromotionList([]);
    }

    public function testAnAmountAPercentAndTheFreeDeliveryOfACartPromotionAreKept(): void
    {
        $list = new DemoPromotionList([
            ['name' => 'Mapy', 'amountOff' => 500, 'days' => 30, 'patterns' => ['mapa-*']],
            ['name' => 'Rabat', 'percentOff' => 5, 'days' => 30, 'minimumOrderGross' => 800_000],
            ['name' => 'Dostawa', 'freeDelivery' => true, 'days' => 30, 'minimumOrderGross' => 200_000],
        ]);

        [$amount, $cart, $delivery] = $list->promotions();

        self::assertSame(['amount', 500, false], [$amount->benefitKind, $amount->benefitValue, $amount->isCart()]);
        self::assertSame(['percent', 5, 800_000, true], [$cart->benefitKind, $cart->benefitValue, $cart->minimumOrderGross, $cart->isCart()]);
        self::assertSame(['free_delivery', null, 200_000, []], [$delivery->benefitKind, $delivery->benefitValue, $delivery->minimumOrderGross, $delivery->patterns]);
    }

    /**
     * @param array{name: string, days: int, percentOff?: int, amountOff?: int, freeDelivery?: bool, patterns?: list<string>, minimumOrderGross?: int} $promotion
     */
    #[DataProvider('invalidKinds')]
    public function testAnInvalidKindOfPromotionIsRejected(array $promotion, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($message);

        new DemoPromotionList([$promotion]);
    }

    /**
     * @return iterable<string, array{array{name: string, days: int, percentOff?: int, amountOff?: int, freeDelivery?: bool, patterns?: list<string>, minimumOrderGross?: int}, string}>
     */
    public static function invalidKinds(): iterable
    {
        yield 'no benefit' => [['name' => 'Promocja', 'days' => 30, 'patterns' => ['namiot-*']], '/exactly one of/'];
        yield 'two benefits' => [['name' => 'Promocja', 'days' => 30, 'percentOff' => 10, 'amountOff' => 100, 'patterns' => ['namiot-*']], '/exactly one of/'];
        yield 'amount of zero' => [['name' => 'Promocja', 'days' => 30, 'amountOff' => 0, 'patterns' => ['namiot-*']], '/benefit.*invalid/'];
        yield 'free delivery without a minimum' => [['name' => 'Promocja', 'days' => 30, 'freeDelivery' => true, 'patterns' => ['namiot-*']], '/needs a minimumOrderGross/'];
        yield 'free delivery switched off' => [['name' => 'Promocja', 'days' => 30, 'freeDelivery' => false, 'minimumOrderGross' => 100], '/freeDelivery: true/'];
        yield 'cart with patterns' => [['name' => 'Promocja', 'days' => 30, 'percentOff' => 5, 'minimumOrderGross' => 100, 'patterns' => ['namiot-*']], '/no variant key patterns/'];
        yield 'cart with a minimum of zero' => [['name' => 'Promocja', 'days' => 30, 'percentOff' => 5, 'minimumOrderGross' => 0], '/minimumOrderGross/'];
        yield 'no scope' => [['name' => 'Promocja', 'days' => 30, 'percentOff' => 5], '/at least one variant key pattern/'];
    }
}
