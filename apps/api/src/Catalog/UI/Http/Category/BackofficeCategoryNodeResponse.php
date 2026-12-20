<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Catalog\Application\Query\BackofficeCategoryNode;
use App\Shared\UI\Http\BoundedCountResponse;

/**
 * A node of the tree of the panel, the schema `CategoryNode` of openapi-admin.json: the
 * node of the store with `version` and `productCount`.
 */
final readonly class BackofficeCategoryNodeResponse
{
    /**
     * @param list<BackofficeCategoryNodeResponse> $children
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $path,
        public int $version,
        public ?BoundedCountResponse $productCount,
        public array $children,
    ) {
    }

    public static function of(BackofficeCategoryNode $node): self
    {
        return new self(
            $node->id,
            $node->name,
            $node->slug,
            $node->path,
            $node->version,
            BoundedCountResponse::ofNullable($node->productCount),
            array_map(self::of(...), $node->children),
        );
    }
}
