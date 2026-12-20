<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Query\CategoryTreeCache;
use App\Catalog\Domain\Category\Category;
use App\Catalog\Domain\Category\CategoryId;
use App\Catalog\Domain\Category\CategoryName;
use App\Catalog\Domain\Category\CategorySlug;
use App\Tests\Support\InMemory\InMemoryCategoryRepository;
use App\Tests\Support\InMemory\InMemoryCategoryTreeVersion;
use PHPUnit\Framework\TestCase;

final class CategoryTreeCacheTest extends TestCase
{
    private InMemoryCategoryRepository $categories;
    private InMemoryCategoryTreeVersion $version;
    private CategoryTreeCache $cache;

    protected function setUp(): void
    {
        $this->categories = new InMemoryCategoryRepository();
        $this->version = new InMemoryCategoryTreeVersion();
        $this->cache = new CategoryTreeCache($this->categories, $this->version);
        $this->add('00000000-0000-4000-8000-000000000001', 'Bieganie', 'bieganie');
    }

    public function testTheSecondReadDoesNotAskTheDatabase(): void
    {
        self::assertSame(['bieganie'], $this->slugs());
        self::assertSame(['bieganie'], $this->slugs());

        self::assertSame(1, $this->categories->reads);
    }

    public function testAChangeOfTheTreeIsVisibleAfterTheVersionChanges(): void
    {
        self::assertSame(['bieganie'], $this->slugs());

        $this->add('00000000-0000-4000-8000-000000000002', 'Turystyka', 'turystyka');
        self::assertSame(['bieganie'], $this->slugs(), 'the copy is used until the version changes');

        $this->version->bump();
        self::assertSame(['bieganie', 'turystyka'], $this->slugs());
        self::assertSame(['bieganie', 'turystyka'], $this->slugs());
        self::assertSame(2, $this->categories->reads);
    }

    public function testWithoutTheVersionTheTreeIsReadEveryTime(): void
    {
        $this->version->down = true;

        self::assertSame(['bieganie'], $this->slugs());
        $this->add('00000000-0000-4000-8000-000000000002', 'Turystyka', 'turystyka');
        self::assertSame(['bieganie', 'turystyka'], $this->slugs());
        self::assertSame(2, $this->categories->reads);
    }

    public function testADownVersionIsNotAskedAgainOnEveryCall(): void
    {
        $this->version->down = true;
        $this->slugs();
        $this->version->down = false;

        self::assertSame(['bieganie'], $this->slugs());
        self::assertSame(['bieganie'], $this->slugs());
        self::assertSame(3, $this->categories->reads, 'within the pause every call reads the tree and never the version');
    }

    /**
     * @return list<string>
     */
    private function slugs(): array
    {
        return array_map(static fn ($node): string => $node->slug, $this->cache->nodes());
    }

    private function add(string $id, string $name, string $slug): void
    {
        $this->categories->save(Category::createRoot(CategoryId::fromString($id), CategoryName::of($name), new CategorySlug($slug)));
    }
}
