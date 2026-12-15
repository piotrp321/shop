<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pricing\Demo;

use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\Infrastructure\Demo\YamlDemoDiscountCodeSource;
use PHPUnit\Framework\TestCase;

/**
 * Guards the real file fixtures/discount-codes.yaml: the three demo codes the spec names.
 */
final class RealDemoDiscountCodesTest extends TestCase
{
    public function testTheFileHasTheDemoCodes(): void
    {
        $list = new YamlDemoDiscountCodeSource(__DIR__.'/../../../../fixtures/discount-codes.yaml')->load();

        $byCode = [];
        foreach ($list->codes() as $code) {
            $byCode[$code->code] = $code;
        }

        self::assertSame(['WITAJ10', 'MINUS50', 'JESIEN15', 'KLUB20', 'WKROTCE15', 'STOP10'], array_keys($byCode));
        self::assertSame([DiscountKind::Percent, 10, null, 0, null], [$byCode['WITAJ10']->kind, $byCode['WITAJ10']->value, $byCode['WITAJ10']->minimumOrderGross, $byCode['WITAJ10']->startsInDays, $byCode['WITAJ10']->endsInDays]);
        self::assertSame([DiscountKind::Amount, 5000, 30000, 0, null], [$byCode['MINUS50']->kind, $byCode['MINUS50']->value, $byCode['MINUS50']->minimumOrderGross, $byCode['MINUS50']->startsInDays, $byCode['MINUS50']->endsInDays]);
        self::assertSame([DiscountKind::Percent, 15, null, -60, -30], [$byCode['JESIEN15']->kind, $byCode['JESIEN15']->value, $byCode['JESIEN15']->minimumOrderGross, $byCode['JESIEN15']->startsInDays, $byCode['JESIEN15']->endsInDays]);
        self::assertSame([100, true], [$byCode['KLUB20']->usageLimit, $byCode['KLUB20']->enabled]);
        self::assertSame([7, true], [$byCode['WKROTCE15']->startsInDays, $byCode['WKROTCE15']->enabled]);
        self::assertFalse($byCode['STOP10']->enabled);
    }
}
