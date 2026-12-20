<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http\Category;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Command\MoveCategory;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class MoveCategoryController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private CategoryResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/categories/{id}/move', name: 'catalog_move_category', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::CATALOG_CATEGORIES_MANAGE)]
    public function __invoke(string $id, #[RequiredKeysBody] MoveCategoryRequest $move): JsonResponse
    {
        // Validated by the payload mapping.
        \assert((null === $move->parentId || \is_string($move->parentId)) && \is_int($move->position) && \is_int($move->version));

        try {
            $this->commandBus->dispatch(new MoveCategory($id, $move->version, $move->parentId, $move->position));
        } catch (\Throwable $cause) {
            throw CategoryResponder::translate($cause, $move);
        }

        return $this->responder->respond($id);
    }
}
