<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * The text of a keyset cursor of a list: base64url without padding of a flat JSON object, so the order of a list can
 * change without changing the API. Each list keeps its own cursor (its keys, what they mean, its own error); this is
 * the one decoding of the text, so a malformed cursor is no cursor in every list alike and never reaches a query.
 */
final class CursorText
{
    /** UTC with microseconds, so a cursor keeps the whole precision of a stored moment. */
    public const string MICROSECONDS = 'Y-m-d\TH:i:s.uP';
    /** UTC, whole seconds: for moments stored in whole seconds. */
    public const string SECONDS = 'Y-m-d\TH:i:sP';

    private const int MAX_TEXT_LENGTH = 2048;
    /** moment() writes UTC only; any other offset is not a cursor (and PostgreSQL rejects offsets beyond +-15:59). */
    private const string MICROSECONDS_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/D';
    private const string SECONDS_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D';
    /** Ids as stored: lower-case UUIDs. */
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * @param array<string, scalar> $data
     */
    public static function encode(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /**
     * @param non-empty-list<string> $keys
     *
     * @return array<mixed>|null the object, with exactly these keys and none of them null; null when the text is no
     *                           such object
     */
    public static function decode(string $text, array $keys): ?array
    {
        if (\strlen($text) > self::MAX_TEXT_LENGTH || 1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $text)) {
            return null;
        }
        $json = base64_decode(strtr($text, '-_', '+/'), true);
        if (false === $json) {
            return null;
        }

        try {
            $data = json_decode($json, true, 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($data) || \count($keys) !== \count($data)) {
            return null;
        }
        foreach ($keys as $key) {
            if (!isset($data[$key])) {
                return null;
            }
        }

        return $data;
    }

    /**
     * @param self::MICROSECONDS|self::SECONDS $format
     */
    public static function moment(\DateTimeImmutable $at, string $format): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format($format);
    }

    /**
     * Only a moment written in the exact format of moment() is one: "2026-02-31" would be moved to March.
     *
     * @param self::MICROSECONDS|self::SECONDS $format
     */
    public static function decodeMoment(mixed $value, string $format): ?\DateTimeImmutable
    {
        $pattern = self::MICROSECONDS === $format ? self::MICROSECONDS_PATTERN : self::SECONDS_PATTERN;
        // The shape is checked first: createFromFormat() throws a ValueError on a NUL byte.
        if (!\is_string($value) || 1 !== preg_match($pattern, $value)) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('!'.$format, $value);
        // PostgreSQL has no year 0 (the year before 1 is 1 BC), so the query would fail with 22008.
        if (false === $at || $at->format($format) !== $value || (int) $at->format('Y') < 1) {
            return null;
        }

        return $at;
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    public static function isUuid(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(self::UUID_PATTERN, $value);
    }
}
