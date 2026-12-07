<?php

declare(strict_types=1);

namespace App\Tests\Unit\Invoicing\Domain;

use App\Invoicing\Domain\KsefNumber;
use App\Invoicing\Domain\KsefRejection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KsefNumberTest extends TestCase
{
    public function testTheNumberEndsWithTheCrc8OfTheRestAsInTheExampleOfTheMinistry(): void
    {
        $number = KsefNumber::of('5265877635', new \DateTimeImmutable('2025-08-26 10:00:00+00:00'), '0100001AF629');

        self::assertSame('5265877635-20250826-0100001AF629-AF', $number->toString());
    }

    public function testTheDayIsTheDayOfTheAcceptanceInWarsaw(): void
    {
        $number = KsefNumber::of('5265877635', new \DateTimeImmutable('2025-08-25 22:30:00+00:00'), '0100001AF629');

        self::assertStringStartsWith('5265877635-20250826-', $number->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNumbers(): iterable
    {
        yield 'wrong CRC-8' => ['5265877635-20250826-0100001AF629-AE'];
        yield 'lower case' => ['5265877635-20250826-0100001af629-AF'];
        yield 'too short' => ['5265877635-20250826-0100001AF62-AF'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidNumbers')]
    public function testANumberOutOfTheFormatOrWithAWrongCrcIsRefused(string $value): void
    {
        self::assertFalse(KsefNumber::isValid($value));
        $this->expectException(\InvalidArgumentException::class);

        KsefNumber::fromString($value);
    }

    public function testARejectionIsStoredAsItsCodeAndDescription(): void
    {
        $rejection = KsefRejection::stored(KsefRejection::of(450, 'Błąd weryfikacji semantyki dokumentu')->toString());

        self::assertSame(450, $rejection->code);
        self::assertSame('Błąd weryfikacji semantyki dokumentu', $rejection->description);
    }
}
