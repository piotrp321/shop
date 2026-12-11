<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

/**
 * A moment of a request: RFC 3339 with a time zone (`Z` or an offset), seconds and an optional fraction. Anything else,
 * also an impossible date or time ("2026-02-31", "24:00"), is no moment: PHP would move it to another one. So is a
 * moment whose year in UTC is outside 1..9999, which PostgreSQL stores and Doctrine cannot read back.
 */
final class Moment
{
    public const string MESSAGE = 'Podaj czas w formacie RFC 3339 ze strefą, np. 2026-11-10T12:00:00Z.';

    private const string PATTERN = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';

    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match(self::PATTERN, $value, $parts)) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second] = $parts;
        if (!checkdate((int) $month, (int) $day, (int) $year) || (int) $year < 1 || (int) $hour > 23 || (int) $minute > 59 || (int) $second > 59) {
            return null;
        }
        $offset = $parts[8];
        if ('Z' !== $offset && ((int) substr($offset, 1, 2) > 23 || (int) substr($offset, 4, 2) > 59)) {
            return null;
        }

        $moment = new \DateTimeImmutable($value);
        $utcYear = (int) $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y');

        return $utcYear < 1 || $utcYear > 9999 ? null : $moment;
    }

    public static function format(?\DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sp');
    }
}
