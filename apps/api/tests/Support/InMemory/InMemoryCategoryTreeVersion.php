<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\CategoryTreeVersion;

final class InMemoryCategoryTreeVersion implements CategoryTreeVersion
{
    public bool $down = false;
    private int $version = 1;

    public function current(): string
    {
        if ($this->down) {
            throw new \RuntimeException('Redis is down');
        }

        return (string) $this->version;
    }

    public function bump(): void
    {
        ++$this->version;
    }
}
