<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain;

use App\Shared\Domain\CursorText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one decoding of the text of a list cursor. The cursors of the lists test only what is theirs (their keys, the
 * sort or level a cursor belongs to, the values of their sorts).
 */
final class CursorTextTest extends TestCase
{
    private const string ID = '0192f0c4-7c1a-7c4e-9a6e-00000000000a';

    public function testAnEncodedObjectDecodesWithItsKeys(): void
    {
        $text = CursorText::encode(['s' => 'name', 'v' => 'Żółta kurtka / XL', 'i' => self::ID]);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $text);
        self::assertSame(['s' => 'name', 'v' => 'Żółta kurtka / XL', 'i' => self::ID], CursorText::decode($text, ['s', 'v', 'i']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noCursor(): iterable
    {
        $encode = static fn (string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        yield 'empty' => [''];
        yield 'not base64url' => ['abc+/='];
        yield 'NUL' => ["abc\0"];
        yield 'over 2048 characters' => [str_repeat('A', 2049)];
        yield 'not JSON' => [$encode('{"t":')];
        yield 'a JSON string' => [$encode('"x"')];
        yield 'a JSON list' => [$encode('["a","b"]')];
        yield 'a key missing' => [$encode('{"t":"a"}')];
        yield 'another key' => [$encode('{"t":"a","x":"b"}')];
        yield 'an extra key' => [$encode('{"t":"a","i":"b","x":"c"}')];
        yield 'a null value' => [$encode('{"t":null,"i":"b"}')];
        yield 'nested deeper than the object' => [$encode('{"t":{"a":1},"i":"b"}')];
    }

    #[DataProvider('noCursor')]
    public function testATextThatIsNoObjectWithExactlyTheKeysIsNoCursor(string $text): void
    {
        self::assertNull(CursorText::decode($text, ['t', 'i']));
    }

    public function testAMomentIsWrittenInUtcAndReadBackWithItsPrecision(): void
    {
        $at = new \DateTimeImmutable('2026-03-01 01:02:03.456789+02:00');

        self::assertSame('2026-02-28T23:02:03.456789+00:00', CursorText::moment($at, CursorText::MICROSECONDS));
        self::assertSame('2026-02-28T23:02:03+00:00', CursorText::moment($at, CursorText::SECONDS));
        self::assertEquals($at, CursorText::decodeMoment('2026-02-28T23:02:03.456789+00:00', CursorText::MICROSECONDS));
        self::assertEquals(new \DateTimeImmutable('2026-02-28T23:02:03+00:00'), CursorText::decodeMoment('2026-02-28T23:02:03+00:00', CursorText::SECONDS));
    }

    /**
     * @return iterable<string, array{mixed, CursorText::MICROSECONDS|CursorText::SECONDS}>
     */
    public static function noMoment(): iterable
    {
        yield 'not a text' => [1767225600, CursorText::SECONDS];
        yield 'a date that does not exist' => ['2026-02-31T00:00:00.000000+00:00', CursorText::MICROSECONDS];
        yield 'another offset' => ['2026-02-28T23:02:03.456789+01:00', CursorText::MICROSECONDS];
        yield 'seconds where microseconds are written' => ['2026-02-28T23:02:03+00:00', CursorText::MICROSECONDS];
        yield 'microseconds where seconds are written' => ['2026-02-28T23:02:03.000000+00:00', CursorText::SECONDS];
        yield 'year 0, which PostgreSQL does not have' => ['0000-01-01T00:00:00+00:00', CursorText::SECONDS];
        yield 'NUL' => ["2026-02-28T23:02:03+00:00\0", CursorText::SECONDS];
    }

    /**
     * @param CursorText::MICROSECONDS|CursorText::SECONDS $format
     */
    #[DataProvider('noMoment')]
    public function testOnlyAMomentInTheExactFormatOfTheCursorIsOne(mixed $value, string $format): void
    {
        self::assertNull(CursorText::decodeMoment($value, $format));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function ids(): iterable
    {
        yield 'lower case' => [self::ID, true];
        yield 'upper case' => [strtoupper(self::ID), false];
        yield 'a line break after it' => [self::ID."\n", false];
        yield 'not a text' => [1, false];
    }

    #[DataProvider('ids')]
    public function testAnIdIsALowerCaseUuid(mixed $value, bool $isId): void
    {
        self::assertSame($isId, CursorText::isUuid($value));
    }
}
