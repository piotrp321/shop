<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetBackofficeCustomer;
use App\Ordering\Application\View\BackofficeCustomerView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The card of a customer in the panel. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeCustomerController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/customers/{customerId}', name: 'ordering_backoffice_customer', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::CUSTOMERS_VIEW)]
    public function __invoke(string $customerId): JsonResponse
    {
        $customer = $this->handle(new GetBackofficeCustomer($customerId));
        \assert($customer instanceof BackofficeCustomerView);

        return new JsonResponse(BackofficeCustomerResponse::of($customer));
    }
}
