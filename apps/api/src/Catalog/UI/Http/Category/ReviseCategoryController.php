<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\ReviseCategory;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class ReviseCategoryController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private CategoryResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/categories/{id}', name: 'catalog_revise_category', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'reviseCategory',
        summary: 'Change the name and the slug of a category',
        description: 'Based on the `version` seen. Requires the `catalog.categories.manage` permission. A new slug changes the address of the category and '
            .'of its descendants in the store; their old addresses redirect to the current ones (`GET /api/v1/categories/redirect`).',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Category id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ReviseCategoryRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The category as saved.', content: new OA\JsonContent(ref: new Model(type: BackofficeCategoryResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.categories.manage` permission (problem details).'),
            new ProblemResponse(404, 'No such category, also an id that is not a UUID (problem details).'),
            new ProblemResponse(409, 'The category changed since the given version (`category-modified`) a sibling has the slug (`category-slug-taken`) or a root would take an address of the store (`category-slug-reserved`); see `CategoryConflictProblem`. Nothing is changed.', 'CategoryConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_CATEGORIES_MANAGE)]
    public function __invoke(string $id, #[RequiredKeysBody] ReviseCategoryRequest $category): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($category->name) && \is_string($category->slug) && \is_int($category->version));

        $this->commandBus->dispatch(new ReviseCategory($id, $category->version, $category->name, $category->slug));

        return $this->responder->respond($id);
    }
}
