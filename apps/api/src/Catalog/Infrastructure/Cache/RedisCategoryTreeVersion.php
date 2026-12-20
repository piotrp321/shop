<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Cache;

use App\Catalog\Application\Port\CategoryTreeVersion;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The version in the pool cache.category_tree (config/packages/framework.yaml: Redis over the one connection of the
 * API, no expiry): a random token that is created by the first read after the key is missing, and removed by bump().
 * The pool is taken on use, as its connection fails on creation, which the caller handles.
 */
final readonly class RedisCategoryTreeVersion implements CategoryTreeVersion
{
    private const string KEY = 'version';

    /**
     * @param \Closure(): CacheInterface $pool
     */
    public function __construct(#[AutowireServiceClosure('cache.category_tree')] private \Closure $pool)
    {
    }

    public function current(): string
    {
        return ($this->pool)()->get(self::KEY, static fn (): string => bin2hex(random_bytes(8)));
    }

    public function bump(): void
    {
        ($this->pool)()->delete(self::KEY);
    }
}
