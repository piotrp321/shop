<?php

declare(strict_types=1);

namespace App\DemoData\Time;

/**
 * The reference moment of a run: every time the generator writes is counted from it, never from the clock. The
 * default is the start of the current UTC day.
 */
final class Anchor
{
    private function __construct()
    {
    }

    /**
     * @param string|null $option an ISO 8601 date, or a date with a time and an offset (relative formats such as "now" are rejected)
     *
     * @throws \InvalidArgumentException when the option is not a date
     */
    public static function resolve(?string $option, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        if (null === $option || '' === $option) {
            return $now->setTimezone($utc)->setTime(0, 0);
        }

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $option)) {
            throw new \InvalidArgumentException(\sprintf('The anchor "%s" is not an ISO 8601 date.', $option));
        }

        try {
            $moment = new \DateTimeImmutable($option, $utc);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(\sprintf('The anchor "%s" is not a date.', $option), 0, $e);
        }

        // A date that does not exist (2026-02-30) is not an error of the parser: it rolls over and only warns.
        $errors = \DateTimeImmutable::getLastErrors();
        if (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new \InvalidArgumentException(\sprintf('The anchor "%s" is not a date.', $option));
        }

        return $moment->setTimezone($utc);
    }
}
