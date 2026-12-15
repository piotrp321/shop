<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\CreateCategory;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

final readonly class CreateCategoryController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private CategoryResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/categories', name: 'catalog_create_category', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createCategory',
        summary: 'Create a category',
        description: 'Creates a category at the end of the children of its parent (of the roots for `parentId` null). Requires the `catalog.categories.manage` permission. '
            .'The tree has at most 4 levels. An address that redirected to another category becomes the address of the new one.',
        tags: ['Catalog'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateCategoryRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The created category.', content: new OA\JsonContent(ref: new Model(type: BackofficeCategoryResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.categories.manage` permission (problem details).'),
            new ProblemResponse(409, 'A sibling has the slug (`category-slug-taken`), a root would take an address of the store (`category-slug-reserved`) or the parent is on the fourth level (`category-too-deep`); see `CategoryConflictProblem`. Nothing is changed.', 'CategoryConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, or the parent does not exist (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_CATEGORIES_MANAGE)]
    public function __invoke(#[RequiredKeysBody] CreateCategoryRequest $category): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($category->name) && \is_string($category->slug) && (null === $category->parentId || \is_string($category->parentId)));

        $id = Uuid::v7()->toRfc4122();
        try {
            $this->commandBus->dispatch(new CreateCategory($id, $category->name, $category->slug, $category->parentId));
        } catch (\Throwable $cause) {
            throw CategoryResponder::translate($cause, $category);
        }

        return $this->responder->respond($id, Response::HTTP_CREATED);
    }
}
