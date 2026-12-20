<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\ReplaceFeaturedCategories;
use App\Content\Application\Query\FeaturedCategoriesView;
use App\Content\Application\Query\GetFeaturedCategories;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The featured categories of the home page in the panel (docs/features/content/spec.md): one list, replaced whole.
 */
final readonly class FeaturedCategoriesController
{
    public function __construct(private ContentGateway $content)
    {
    }

    #[Route('/api/v1/admin/content/featured-categories', name: 'content_featured_categories', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(): JsonResponse
    {
        return $this->respond();
    }

    #[Route('/api/v1/admin/content/featured-categories', name: 'content_replace_featured_categories', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function replace(#[RequiredKeysBody] FeaturedCategoriesRequest $categories): JsonResponse
    {
        \assert(\is_array($categories->categoryIds) && \is_int($categories->version));
        /** @var list<string> $ids */
        $ids = $categories->categoryIds;
        $this->content->write(new ReplaceFeaturedCategories($ids, $categories->version), $categories, true);

        return $this->respond();
    }

    private function respond(): JsonResponse
    {
        $categories = $this->content->read(new GetFeaturedCategories());
        \assert($categories instanceof FeaturedCategoriesView);

        return new JsonResponse(FeaturedCategoriesResponse::of($categories));
    }
}
