<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Port\CategoryTreeVersion;
use App\Catalog\Domain\Category\CategoryRepository;

/**
 * The category tree of the listing reads, kept in the memory of the process (the FrankenPHP worker keeps the service
 * between requests) instead of read and built on every request. A copy is used while the shared version of the tree
 * (CategoryTreeVersion) is the one it was read under and is not older than MAX_AGE_SECONDS; the age limit covers the
 * writers that do not bump the version (the seed and the generator of the demo data write the tables directly).
 * Without the version (the shared store is down) every call reads the tree, as before the cache; the store is not asked
 * again for RETRY_AFTER_SECONDS, so a store that is down or slow does not add its timeout to every request. The writes of the
 * tree never use it: they read under the lock of the tree.
 */
final class CategoryTreeCache
{
    private const int MAX_AGE_SECONDS = 10;
    private const int RETRY_AFTER_SECONDS = 5;

    /** @var list<CategoryNode>|null */
    private ?array $nodes = null;
    private ?string $version = null;
    private int $readAt = 0;
    private int $unavailableUntil = 0;

    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly CategoryTreeVersion $versions,
    ) {
    }

    /**
     * @return list<CategoryNode> the roots
     */
    public function nodes(): array
    {
        $now = (int) (hrtime(true) / 1_000_000_000);
        if ($now < $this->unavailableUntil) {
            return CategoryTreeBuilder::build($this->categories->all());
        }
        try {
            $version = $this->versions->current();
        } catch (\Throwable) {
            $this->nodes = null;
            $this->unavailableUntil = $now + self::RETRY_AFTER_SECONDS;

            return CategoryTreeBuilder::build($this->categories->all());
        }

        if (null !== $this->nodes && $version === $this->version && $now - $this->readAt < self::MAX_AGE_SECONDS) {
            return $this->nodes;
        }

        // The version is read before the tree: a change committed in between leaves the copy under the old version,
        // so the next call reads again.
        $this->nodes = CategoryTreeBuilder::build($this->categories->all());
        $this->version = $version;
        $this->readAt = $now;

        return $this->nodes;
    }
}
