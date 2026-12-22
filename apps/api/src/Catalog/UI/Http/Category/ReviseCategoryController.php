<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\ReviseCategory;
use App\Shared\UI\Http\RequiredKeysBody;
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
    #[IsGranted(PermissionCatalog::CATALOG_CATEGORIES_MANAGE)]
    public function __invoke(string $id, #[RequiredKeysBody] ReviseCategoryRequest $category): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($category->name) && \is_string($category->slug) && \is_int($category->version));

        $this->commandBus->dispatch(new ReviseCategory($id, $category->version, $category->name, $category->slug));

        return $this->responder->respond($id);
    }
}
