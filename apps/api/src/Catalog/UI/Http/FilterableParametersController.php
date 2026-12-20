<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\AddFilterableParameter;
use App\Catalog\Application\Command\RemoveFilterableParameter;
use App\Catalog\Application\Port\FilterableParameters;
use App\Shared\UI\Http\RequiredKeysBody;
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
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function list(): JsonResponse
    {
        return $this->respond(Response::HTTP_OK);
    }

    #[Route('/api/v1/admin/filterable-parameters', name: 'catalog_add_filterable_parameter', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_MANAGE)]
    public function add(#[RequiredKeysBody] FilterableParameterRequest $parameter): JsonResponse
    {
        \assert(\is_string($parameter->name));
        $this->commandBus->dispatch(new AddFilterableParameter($parameter->name));

        return $this->respond(Response::HTTP_CREATED);
    }

    #[Route('/api/v1/admin/filterable-parameters/{name}', name: 'catalog_remove_filterable_parameter', requirements: ['name' => '.+'], methods: ['DELETE'])]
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
