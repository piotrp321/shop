<?php

declare(strict_types=1);

namespace App\Shared\UI\Console;

/**
 * The --batch-size of the batch commands of the retention: a positive integer of at most six digits, written plainly
 * (no sign, no leading zero, no fraction).
 */
final class BatchSize
{
    public const string INVALID = 'The batch size must be a positive integer of at most six digits. Nothing was changed.';

    public static function parse(string $text): ?int
    {
        return 1 === preg_match('/^[1-9][0-9]{0,5}$/', $text) ? (int) $text : null;
    }
}
