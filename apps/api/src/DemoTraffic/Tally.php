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

    /** @var array<string, array<string, int>> */
    private array $refusals = [];

    /**
     * @param 'done'|'failed' $outcome
     */
    public function add(string $kind, string $outcome): void
    {
        $this->count($kind, $outcome);
    }

    public function refuse(string $kind, string $reason): void
    {
        $this->count($kind, 'refused');
        $this->refusals[$kind][$reason] = ($this->refusals[$kind][$reason] ?? 0) + 1;
    }

    /**
     * The refusals of the kind by reason, the most frequent first.
     *
     * @return array<string, int>
     */
    public function refusals(string $kind): array
    {
        $reasons = $this->refusals[$kind] ?? [];
        arsort($reasons);

        return $reasons;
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

    /**
     * @param 'done'|'refused'|'failed' $outcome
     */
    private function count(string $kind, string $outcome): void
    {
        $this->counts[$kind] ??= ['done' => 0, 'refused' => 0, 'failed' => 0];
        ++$this->counts[$kind][$outcome];
    }
}
