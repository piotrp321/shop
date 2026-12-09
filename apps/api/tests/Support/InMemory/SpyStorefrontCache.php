<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Shared\Infrastructure\Http\Cache\StorefrontCache;
use App\Shared\Infrastructure\Http\Cache\StorefrontCacheFailure;

/**
 * Records the invalidations instead of sending them; fails every call while $failure is set.
 */
final class SpyStorefrontCache implements StorefrontCache
{
    /** @var list<string> "tags:<tag> <tag>", "purge:<tag> <tag>", "purgeAll", "purgePages" or "purgeSitemap", in order */
    public array $calls = [];
    public ?StorefrontCacheFailure $failure = null;

    public function invalidateTags(array $tags): void
    {
        $this->record('tags:'.implode(' ', $tags));
    }

    public function purgeTags(array $tags): void
    {
        $this->record('purge:'.implode(' ', $tags));
    }

    public function purgeAll(): void
    {
        $this->record('purgeAll');
    }

    public function purgePages(): void
    {
        $this->record('purgePages');
    }

    public function purgeSitemap(): void
    {
        $this->record('purgeSitemap');
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;
        if (null !== $this->failure) {
            throw $this->failure;
        }
    }
}
