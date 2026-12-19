<?php

declare(strict_types=1);

namespace App\DemoTraffic;

/**
 * The actions of one run by kind: done, refused by a rule of the shop (a conflict the real users would meet too) and
 * failed for another reason.
 */
final class Tally
{
    /** @var array<string, array{done: int, refused: int, failed: int}> */
    private array $counts = [];

    /**
     * @param 'done'|'refused'|'failed' $outcome
     */
    public function add(string $kind, string $outcome): void
    {
        $this->counts[$kind] ??= ['done' => 0, 'refused' => 0, 'failed' => 0];
        ++$this->counts[$kind][$outcome];
    }

    /**
     * @return array<string, array{done: int, refused: int, failed: int}>
     */
    public function counts(): array
    {
        ksort($this->counts);

        return $this->counts;
    }

    public function failed(): int
    {
        return array_sum(array_column($this->counts, 'failed'));
    }
}
