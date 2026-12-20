<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\BackofficeCategoryNode;
use App\Catalog\Application\Query\GetBackofficeCategoryTree;
use App\Catalog\UI\Http\Category\BackofficeCategoryNodeResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The category tree for the staff (the filters of the lists and the screen of the categories): the tree of the store
 * with the version of every category and, with `withCounts=true`, its direct products; behind the `backoffice`
 * firewall and never cached.
 */
final class BackofficeCategoryTreeController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/categories', name: 'catalog_backoffice_category_tree', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(Request $request): JsonResponse
    {
        $withCounts = $request->query->all()['withCounts'] ?? null;
        if (null !== $withCounts && 'true' !== $withCounts) {
            throw new ValidationFailedException($withCounts, new ConstraintViolationList([new ConstraintViolation('Parametr withCounts przyjmuje tylko wartość true.', null, [], $withCounts, 'withCounts', null)]));
        }

        /** @var list<BackofficeCategoryNode> $tree */
        $tree = $this->handle(new GetBackofficeCategoryTree(null !== $withCounts));

        return new JsonResponse(array_map(BackofficeCategoryNodeResponse::of(...), $tree));
    }
}
