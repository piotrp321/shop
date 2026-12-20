<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Catalog\Application\Query\BackofficeCategoryView;

final readonly class BackofficeCategoryResponse
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $path,
        public ?string $parentId,
        public int $version,
    ) {
    }

    public static function of(BackofficeCategoryView $view): self
    {
        return new self($view->id, $view->name, $view->slug, $view->path, $view->parentId, $view->version);
    }
}
