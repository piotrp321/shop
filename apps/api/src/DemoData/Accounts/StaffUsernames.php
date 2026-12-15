<?php

declare(strict_types=1);

namespace App\DemoData\Accounts;

/**
 * The usernames of the staff in the order of their numbers: the first holder of a base (`a.kowalski`) keeps it, the next
 * ones get the number of the occurrence after it (`a.kowalski2`). A username depends on the numbers before it, so they are
 * computed once, in order, and kept (a surname has no digits, so a suffixed username never meets another base).
 */
final class StaffUsernames
{
    /** @var list<string> */
    private array $usernames = [];
    /** @var array<string, int> */
    private array $seen = [];

    /**
     * @param \Closure(int): string $baseOf the base of the number
     */
    public function usernameOf(int $number, \Closure $baseOf): string
    {
        while (\count($this->usernames) < $number) {
            $base = $baseOf(\count($this->usernames) + 1);
            $this->seen[$base] = ($this->seen[$base] ?? 0) + 1;
            $this->usernames[] = 1 === $this->seen[$base] ? $base : $base.$this->seen[$base];
        }

        return $this->usernames[$number - 1];
    }
}
