<?php

declare(strict_types=1);

namespace App\Tests\Unit\PaymentSimulator;

use App\PaymentSimulator\Amounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmountsTest extends TestCase
{
    #[DataProvider('formats')]
    public function testFormatsMinorUnitsAsADecimalStringWithoutFloats(int $minor, string $expected): void
    {
        self::assertSame($expected, Amounts::format($minor));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function formats(): iterable
    {
        yield 'zero' => [0, '0.00'];
        yield 'one grosz' => [1, '0.01'];
        yield 'ten groszy' => [10, '0.10'];
        yield 'a round amount' => [12_300, '123.00'];
        yield 'the vector amount' => [12_345, '123.45'];
        yield 'beyond a float' => [9_007_199_254_740_993, '90071992547409.93'];
    }
}
