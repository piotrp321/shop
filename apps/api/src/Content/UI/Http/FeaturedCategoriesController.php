<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Content\Application\Command\ReplaceFeaturedCategories;
use App\Content\Application\Query\FeaturedCategoriesView;
use App\Content\Application\Query\GetFeaturedCategories;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getFeaturedCategories',
        summary: 'The featured categories of the home page',
        description: 'The ids of the categories in their order, with the version of the list (0 until the first list is saved). Requires the `marketing.content.manage` permission.',
        tags: ['Content'],
        responses: [
            new OA\Response(response: 200, description: 'The list.', content: new OA\JsonContent(ref: new Model(type: FeaturedCategoriesResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_CONTENT_MANAGE)]
    public function get(): JsonResponse
    {
        return $this->respond();
    }

    #[Route('/api/v1/admin/content/featured-categories', name: 'content_replace_featured_categories', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'replaceFeaturedCategories',
        summary: 'Replace the featured categories of the home page',
        description: 'Sends the whole list as it should be (up to 12 existing categories, each once, in the order they are shown), based on the '
            .'`version` seen (0 when no list was saved yet). Requires the `marketing.content.manage` permission. The home page of the store is purged.',
        tags: ['Content'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: FeaturedCategoriesRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The list as saved.', content: new OA\JsonContent(ref: new Model(type: FeaturedCategoriesResponse::class))),
            new ProblemResponse(400, ContentProblems::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_STAFF_TOKEN),
            new ProblemResponse(403, ContentProblems::FORBIDDEN),
            new ProblemResponse(409, ContentProblems::CHANGED),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A key is missing or of a wrong type, there are more than 12 categories, an id is no UUID or repeats (at `categoryIds`), an id names a category that does not exist (at `categoryIds[i]`) (problem details with `violations`, each at its field, with a Polish `title`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
