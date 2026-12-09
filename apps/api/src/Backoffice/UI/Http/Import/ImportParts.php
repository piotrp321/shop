<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Import;

/**
 * The list of parts of an upload in a request body (I1): at most one violation, at the first wrong place (the list, an
 * element or its field); the numbers are 1 to 10000 and differ.
 */
final class ImportParts
{
    public const int MAX_NUMBER = 10000;
    private const string PART = 'Część musi być obiektem z numerem i sumą kontrolną.';
    private const string NUMBER = 'Numer części musi być liczbą całkowitą od 1 do 10000.';
    private const string REPEATED = 'Numer części się powtarza.';

    /**
     * @param \Closure(mixed): bool $valid whether the value of the field is valid
     *
     * @return array{string, string}|null the path and the message of the violation, null for none
     */
    public static function violation(mixed $parts, int $max, string $field, \Closure $valid, string $message, string $listMessage): ?array
    {
        if (!\is_array($parts) || !array_is_list($parts) || [] === $parts || \count($parts) > $max) {
            return ['parts', $listMessage];
        }
        $seen = [];
        foreach ($parts as $index => $part) {
            $path = 'parts['.$index.']';
            if (!\is_array($part) || array_is_list($part)) {
                return [$path, self::PART];
            }
            $number = $part['number'] ?? null;
            if (!\is_int($number) || $number < 1 || $number > self::MAX_NUMBER) {
                return [$path.'.number', self::NUMBER];
            }
            if (isset($seen[$number])) {
                return [$path.'.number', self::REPEATED];
            }
            $seen[$number] = true;
            if (!$valid($part[$field] ?? null)) {
                return [$path.'.'.$field, $message];
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $parts validated by violation()
     *
     * @return array<int, string> number => the value of the field, by number
     */
    public static function byNumber(array $parts, string $field): array
    {
        $byNumber = [];
        foreach ($parts as $part) {
            \assert(\is_int($part['number']) && \is_string($part[$field]));
            $byNumber[$part['number']] = $part[$field];
        }
        ksort($byNumber);

        return $byNumber;
    }
}
