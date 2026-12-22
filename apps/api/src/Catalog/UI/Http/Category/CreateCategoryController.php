<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\CreateCategory;
use App\Shared\UI\Http\RequiredKeysBody;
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
