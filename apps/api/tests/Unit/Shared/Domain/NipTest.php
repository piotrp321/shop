<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\Nip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The local check of a Polish tax identification number (docs/features/invoicing/spec.md, D12): ten digits once the
 * spaces and hyphens a person types are removed, beginning with a tax office code the KSeF accepts (TNrNIP), with the
 * checksum of weights 6,5,7,2,3,4,5,6,7.
 */
final class NipTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valid(): iterable
    {
        yield 'digits' => ['1234563218', '1234563218'];
        yield 'hyphens of a company' => ['123-456-32-18', '1234563218'];
        yield 'hyphens of a person' => ['123-45-63-218', '1234563218'];
        yield 'spaces' => [' 526 025 02 74 ', '5260250274'];
        yield 'checksum 0' => ['1100000000', '1100000000'];
        yield 'a 0 second' => ['1010000002', '1010000002'];
        yield 'a 0 third' => ['5200000007', '5200000007'];
    }

    #[DataProvider('valid')]
    public function testAValidNumberIsItsTenDigits(string $typed, string $digits): void
    {
        self::assertSame($digits, Nip::digits($typed));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'wrong checksum' => ['1234563219'];
        yield 'nine digits' => ['123456321'];
        yield 'eleven digits' => ['12345632180'];
        yield 'a checksum of 10 has no digit' => ['1234567890'];
        yield 'a letter' => ['12345632I8'];
        yield 'the country prefix' => ['PL1234563218'];
        yield 'full width digits' => ['１２３４５６３２１８'];
        yield 'Arabic-Indic digits' => ['١٢٣٤٥٦٣٢١٨'];
        yield 'a dot' => ['123.456.32.18'];
        yield 'a non-breaking space' => ["123\u{A0}4563218"];
        yield 'a line feed' => ["1234563218\n"];
        yield 'zeros' => ['0000000000'];
        yield 'a 0 first, with the checksum' => ['0123456789'];
        yield '00 after the first digit, with the checksum (the KSeF refuses it)' => ['7007435673'];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidNumberHasNoDigits(string $typed): void
    {
        self::assertNull(Nip::digits($typed));
    }
}
