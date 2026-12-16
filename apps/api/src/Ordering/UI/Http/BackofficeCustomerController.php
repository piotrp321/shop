<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\GetBackofficeCustomer;
use App\Ordering\Application\View\BackofficeCustomerView;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getCustomer',
        summary: 'Customer card',
        description: 'The contact of the newest order of the customer, the summary of its orders (all, the paid ones and their gross value without the refunds taken off, the refunds of '
            .'those orders that were transferred, the first and the last one) and the address book of the account. Its orders are the order list with `customerId`, its billing details '
            .'`/customers/{customerId}/billing-details`. Requires the `customers.view` permission.',
        tags: ['Customers'],
        parameters: [
            new OA\Parameter(name: 'customerId', in: 'path', required: true, description: 'The id of the account of the store (`sub` of its token), as in `customerId` of the list.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 255)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The customer.', content: new OA\JsonContent(ref: new Model(type: BackofficeCustomerResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `customers.view` permission (problem details).'),
            new ProblemResponse(404, 'No customer with this id: no account with an order (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::CUSTOMERS_VIEW)]
    public function __invoke(string $customerId): JsonResponse
    {
        $customer = $this->handle(new GetBackofficeCustomer($customerId));
        \assert($customer instanceof BackofficeCustomerView);

        return new JsonResponse(BackofficeCustomerResponse::of($customer));
    }
}
