<?php

declare(strict_types=1);

namespace App\DemoData\Verify;

/**
 * The line of a violation that names what it found: the first few items and "and more" when there are more, and with
 * counted() how many there are in all, so the line changes with every violation of its kind, also one beyond the shown
 * items (the comparison before and after a run of the load scenario, W13 of docs/features/performance-program/plan.md).
 */
final class Listing
{
    public const int SHOWN = 10;

    private function __construct()
    {
    }

    /**
     * @param list<string> $items the items found, at most one more than shown is enough to say "and more"
     *
     * @return list<string> the line, or none when nothing was found
     */
    public static function of(string $what, array $items): array
    {
        if ([] === $items) {
            return [];
        }
        $shown = \array_slice($items, 0, self::SHOWN);

        return [\sprintf('%s: %s%s.', $what, implode(', ', $shown), \count($items) > self::SHOWN ? ' and more' : '')];
    }

    /**
     * @param list<string> $items the first items found, at most one more than shown is enough to say "and more"
     * @param int          $total how many there are in all
     *
     * @return list<string> the line, or none when nothing was found
     */
    public static function counted(string $what, array $items, int $total): array
    {
        if ([] === $items) {
            return [];
        }
        $shown = \array_slice($items, 0, self::SHOWN);

        return [\sprintf('%s: %s%s; %d in all.', $what, implode(', ', $shown), max($total, \count($items)) > self::SHOWN ? ' and more' : '', max($total, \count($items)))];
    }
}
