<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\AddFilterableParameter;
use App\Catalog\Application\Command\RemoveFilterableParameter;
use App\Catalog\Application\Port\FilterableParameters;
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

/**
 * The global list of filterable parameters in the panel (docs/features/search-completeness/spec.md). A change starts
 * the reindexing of the products with the parameter in the background; the store shows it when that ends.
 */
final readonly class FilterableParametersController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private FilterableParameters $parameters,
    ) {
    }

    #[Route('/api/v1/admin/filterable-parameters', name: 'catalog_filterable_parameters', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listFilterableParameters',
        summary: 'Filterable parameters',
        description: 'The names of the parameters the store offers as filters, at most 500, in the order of their names without regard to case.',
        tags: ['Catalog'],
        responses: [
            new OA\Response(response: 200, description: 'The list.', content: new OA\JsonContent(ref: '#/components/schemas/FilterableParameterList')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function list(): JsonResponse
    {
        return $this->respond(Response::HTTP_OK);
    }

    #[Route('/api/v1/admin/filterable-parameters', name: 'catalog_add_filterable_parameter', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'addFilterableParameter',
        summary: 'Add a filterable parameter',
        description: 'Puts the name on the list and starts the reindexing of the products with a parameter of that name in the background: the '
            .'store offers the filter once it ends (minutes on the full catalog). Requires the `catalog.products.manage` permission.',
        tags: ['Catalog'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: FilterableParameterRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The list after the change.', content: new OA\JsonContent(ref: '#/components/schemas/FilterableParameterList')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.manage` permission (problem details).'),
            new ProblemResponse(409, 'The name is on the list without regard to case (`filterable-parameter-exists`) or the list has 500 names (`filterable-parameters-full`); see `FilterableParameterConflictProblem`. Nothing is changed.', 'FilterableParameterConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The name is invalid or missing (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function add(#[RequiredKeysBody] FilterableParameterRequest $parameter): JsonResponse
    {
        \assert(\is_string($parameter->name));
        $this->commandBus->dispatch(new AddFilterableParameter($parameter->name));

        return $this->respond(Response::HTTP_CREATED);
    }

    #[Route('/api/v1/admin/filterable-parameters/{name}', name: 'catalog_remove_filterable_parameter', requirements: ['name' => '.+'], methods: ['DELETE'])]
    #[Security(name: 'backoffice')]
    #[OA\Delete(
        operationId: 'removeFilterableParameter',
        summary: 'Remove a filterable parameter',
        description: 'Takes the name off the list and starts the reindexing of the products with it in the background: the store stops offering '
            .'the filter once it ends. Requires the `catalog.products.manage` permission.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'name', in: 'path', required: true, description: 'The name, URL-encoded; compared without regard to case.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 60)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The list after the change.', content: new OA\JsonContent(ref: '#/components/schemas/FilterableParameterList')),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `catalog.products.manage` permission (problem details).'),
            new ProblemResponse(404, 'The name is not on the list (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function remove(string $name): JsonResponse
    {
        $this->commandBus->dispatch(new RemoveFilterableParameter($name));

        return $this->respond(Response::HTTP_OK);
    }

    private function respond(int $status): JsonResponse
    {
        return new JsonResponse(['items' => array_map(static fn (string $name): array => ['name' => $name], $this->parameters->all())], $status);
    }
}
