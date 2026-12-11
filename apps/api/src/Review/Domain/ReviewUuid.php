<?php

declare(strict_types=1);

namespace App\Review\Domain;

/**
 * The one check of the UUID identifiers of Review (its own and the copied product ids).
 */
final class ReviewUuid
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public static function isValid(string $value): bool
    {
        return 1 === preg_match(self::PATTERN, strtolower($value));
    }

    /**
     * @return string the UUID in lower case
     *
     * @throws \InvalidArgumentException
     */
    public static function normalise(string $value, string $name): string
    {
        if (!self::isValid($value)) {
            throw new \InvalidArgumentException($name.' must be a UUID.');
        }

        return strtolower($value);
    }
}
