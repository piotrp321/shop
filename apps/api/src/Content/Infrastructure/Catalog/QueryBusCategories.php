<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Catalog;

use App\Catalog\Application\Query\CategoryNode;
use App\Catalog\Application\Query\GetCategoryIdsBySlugPaths;
use App\Catalog\Application\Query\GetCategoryTree;
use App\Content\Application\Port\Categories;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The categories of Catalog through its queries on query.bus.
 */
final class QueryBusCategories implements Categories
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function missing(array $ids): array
    {
        $tree = $this->handle(new GetCategoryTree());
        \assert(\is_array($tree));
        $existing = [];
        self::collect($tree, $existing);

        return array_values(array_filter($ids, static fn (string $id): bool => !isset($existing[strtolower($id)])));
    }

    public function idsBySlugPath(array $slugPaths): array
    {
        $ids = $this->handle(new GetCategoryIdsBySlugPaths($slugPaths));
        \assert(\is_array($ids));

        /** @var array<string, string> $ids */
        return $ids;
    }

    /**
     * @param array<array-key, mixed> $nodes
     * @param array<string, true>     $existing
     */
    private static function collect(array $nodes, array &$existing): void
    {
        foreach ($nodes as $node) {
            \assert($node instanceof CategoryNode);
            $existing[strtolower($node->id)] = true;
            self::collect($node->children, $existing);
        }
    }
}
