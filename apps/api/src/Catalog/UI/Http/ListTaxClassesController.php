<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Catalog\Application\Query\ListTaxClasses;
use App\Catalog\Application\Query\TaxClassView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ListTaxClassesController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/tax-classes', name: 'catalog_backoffice_tax_classes', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CATALOG_PRODUCTS_VIEW)]
    public function __invoke(): JsonResponse
    {
        /** @var list<TaxClassView> $classes */
        $classes = $this->handle(new ListTaxClasses());

        return new JsonResponse(array_map(TaxClassResponse::of(...), $classes));
    }
}
